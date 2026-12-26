<?php

declare(strict_types=1);

namespace Tariffler\Core\Access;

use Closure;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Database\PostgresConnection;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\JoinClause;
use InvalidArgumentException;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;
use RuntimeException;
use stdClass;
use Tariffler\Core\Catalog\SlotRegistry;
use Tariffler\Core\Data\CanonicalJson;
use Tariffler\Core\Data\CoveragePath;
use Tariffler\Core\Data\DecisionBatch;
use Tariffler\Core\Data\Ref;
use Tariffler\Core\Data\SignedSnapshot;
use Tariffler\Core\Data\SubjectRef;
use Tariffler\Core\Enums\DecisionOutcome;
use Tariffler\Core\Enums\FundingMode;
use Tariffler\Core\Enums\RuleState;
use Tariffler\Core\Enums\SnapshotProfile;
use Tariffler\Core\Paritone\LegacyUuidBridge;
use Tariffler\Core\Storage\CatalogStore;
use Throwable;

/**
 * Exports RFC 8785 JCS canonical entitlement snapshots signed with PureEdDSA Ed25519
 * and accompanied by SHA-256 Merkle leaf inclusion proofs.
 */
#[Spi(kind: SpiKind::Call, since: '0.1')]
final readonly class SignedSnapshotExporter
{
    public const string ENVELOPE_SCHEMA = 'entitlement.snapshot.v1';

    public const string ALGORITHM = 'Ed25519';

    public const string CANONICALIZATION = 'rfc8785-jcs';

    /** @var list<string> */
    public const array FUNDING_MODES = [
        'direct',
        'self_pay',
        'hybrid_partner_sponsored',
    ];

    /**
     * Root or nested envelope fields reserved exclusively for external multi-plane
     * license compilers and strictly forbidden in Tariffler Plane C snapshots.
     *
     * @var list<string>
     */
    private const array FORBIDDEN_ENVELOPE_KEYS = [
        'planeAInstance',
        'planeBRegcontent',
        'plane_a_instance',
        'plane_b_regcontent',
        'hwBinding',
        'hw_binding',
        'envelopeSeq',
        'envelope_seq',
        'signatureEd25519',
    ];

    /**
     * Canonical `trf_meters.meter_key` identifiers designating an AI credits `finite_grants` pool
     * eligible to back Plane C `monthly_ai_credits_minor` / `remaining_ai_credits_minor`.
     *
     * @var list<string>
     */
    public const array AI_CREDITS_METER_KEYS = [
        'ai_credits',
        'ai_credits_minor',
        'ai.credits',
        'ai:credits',
        'monthly_ai_credits',
        'monthly_ai_credits_minor',
        'ai.credits.monthly',
    ];

    /** @var list<string> */
    private const array REQUIRED_COMMERCIAL_QUOTA_FIELDS = [
        'max_storage_bytes',
        'monthly_ai_credits_minor',
    ];

    /** @var list<string> */
    private const array COMMERCIAL_QUOTA_STRING_FIELDS = [
        'max_storage_bytes',
        'monthly_ai_credits_minor',
        'used_storage_bytes',
        'remaining_storage_bytes',
        'remaining_ai_credits_minor',
    ];

    /** @var list<string> */
    private const array COMMERCIAL_QUOTA_INT_FIELDS = [
        'max_active_orgs',
        'max_active_venues',
        'max_concurrent_seats',
        'occupied_seats',
    ];

    private const int MAX_SAFE_JCS_INT = 9_007_199_254_740_991;

    private const string MAX_SIGNED_INT64 = '9223372036854775807';

    private const int MAX_CONSISTENT_EXPORT_ATTEMPTS = 3;

    private const string UUID_PATTERN = '/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/i';

    /**
     * Assert that this exporter supports issuing the requested wire format profile.
     *
     * SignedSnapshotExporter strictly emits `tariffler_php_extended_v1`; legacy closed
     * Paritone envelopes must never be synthesized or converted here.
     */
    public static function assertProfileCompatible(SnapshotProfile $profile): void
    {
        if ($profile !== SnapshotProfile::TarifflerPhpExtendedV1) {
            throw new InvalidArgumentException(
                "SignedSnapshotExporter only supports issuing profile [{$profile->value} is incompatible; expected ".SnapshotProfile::TarifflerPhpExtendedV1->value.'].',
            );
        }
    }

    /**
     * @param  (Closure(SubjectRef, DecisionBatch, ?string): array<string, mixed>)|null  $storageGaugeReader
     * @param  (Closure(SubjectRef, DecisionBatch, ?string): ?array<string, mixed>)|null  $seatOccupancyReader
     * @param  (Closure(SubjectRef, DecisionBatch, ?string): ?list<array<string, mixed>>)|null  $finiteGrantsReader
     */
    public function __construct(
        private DecideAccess $decide,
        private ?CatalogStore $catalog = null,
        private ?Closure $storageGaugeReader = null,
        private ?Closure $seatOccupancyReader = null,
        private ?Closure $finiteGrantsReader = null,
    ) {}

    /** @param  array<array-key, mixed>  $metadata */
    private static function registry(array $metadata): SlotRegistry
    {
        if (! array_key_exists('product_code', $metadata)) {
            return SlotRegistry::forProduct('aifina');
        }
        if (! is_string($metadata['product_code'])) {
            throw new InvalidArgumentException('Snapshot product_code must be a string.');
        }

        return SlotRegistry::forProduct($metadata['product_code']);
    }

    /**
     * Compile and sign an entitlement snapshot for a subject and feature list.
     *
     * @param  list<string>  $featureKeys
     * @param  array<string, array<string, mixed>>  $quotas
     * @param  array<string, mixed>  $context
     */
    public function exportBatch(
        SubjectRef $subject,
        array $featureKeys,
        string $keyId,
        string $secretKey,
        DateTimeImmutable $expiresAt,
        array $quotas = [],
        array $context = [],
        ?DateTimeImmutable $issuedAt = null,
    ): SignedSnapshot {
        $historical = self::isHistoricalContext($context);
        for ($attempt = 1; $attempt <= self::MAX_CONSISTENT_EXPORT_ATTEMPTS; $attempt++) {
            $batch = $this->decide->decideMany($subject, $featureKeys, $context);
            $epoch = $batch->policyEpoch ?? 0;
            $drift = $batch->policyEpoch === null
                ? null
                : $this->detectEpochDrift($subject->space->externalId, $batch->policyEpoch, $historical);
            if ($drift !== null) {
                if ($attempt === self::MAX_CONSISTENT_EXPORT_ATTEMPTS) {
                    throw new RuntimeException($drift);
                }

                continue;
            }

            return $this->exportFromBatch(
                $subject,
                $batch,
                $epoch,
                $keyId,
                $secretKey,
                $expiresAt,
                $quotas,
                $issuedAt ?? $batch->knownAt,
            );
        }

        throw new RuntimeException('Snapshot export aborted after exhausting consistent boundary retries.');
    }

    /**
     * Export and sign a pre-compiled DecisionBatch.
     *
     * @param  array<string, array<string, mixed>>  $quotas
     */
    public function exportFromBatch(
        SubjectRef $subject,
        DecisionBatch $batch,
        int $policyEpoch,
        string $keyId,
        string $secretKey,
        DateTimeImmutable $expiresAt,
        array $quotas = [],
        ?DateTimeImmutable $issuedAt = null,
    ): SignedSnapshot {
        $features = [];
        foreach ($batch->decisions as $featureKey => $decision) {
            $limitMinor = $decision->limitMinor;
            if ($decision->ruleState === RuleState::Unlimited) {
                $limitMinor = null;
            }
            self::assertLimit($limitMinor);
            $features[(string) $featureKey] = [
                'outcome' => $decision->outcome->value,
                'reason' => $decision->reason->value,
                'rule_state' => $decision->ruleState?->value,
                'limit_minor' => $limitMinor,
                'attributes' => $decision->attributes,
            ];
        }

        return $this->exportPayload(
            $subject->space->externalId,
            $subject->beneficiary,
            $policyEpoch,
            $issuedAt ?? $batch->knownAt,
            $expiresAt,
            $features,
            $quotas,
            $keyId,
            $secretKey,
        );
    }

    /**
     * Build, canonicalize (RFC 8785 JCS), compute SHA-256 Merkle proofs, and sign a snapshot payload.
     * Public payload values use stdClass when PHP array encoding would change the JSON type.
     *
     * @param  array<string, array<string, mixed>>  $features
     * @param  array<string, array<string, mixed>>  $quotas
     */
    public function exportPayload(
        string $spaceId,
        Ref $subject,
        int $policyEpoch,
        DateTimeImmutable $issuedAt,
        DateTimeImmutable $expiresAt,
        array $features,
        array $quotas,
        string $keyId,
        string $secretKey,
    ): SignedSnapshot {
        self::assertSodium();
        if ($keyId === '' || $policyEpoch < 0 || $expiresAt <= $issuedAt) {
            throw new InvalidArgumentException('Snapshot requires a non-empty key ID, non-negative policy_epoch, and expires_at > issued_at.');
        }
        if (strlen($secretKey) !== SODIUM_CRYPTO_SIGN_SECRETKEYBYTES) {
            throw new InvalidArgumentException('Ed25519 secret key length is invalid.');
        }

        $normalizedFeatures = self::normalizeFeatures($features);
        $normalizedQuotas = self::normalizeQuotas($quotas);
        $spaceId = Ref::normalizeId($spaceId);
        $subjectPayload = (object) [
            'namespace' => $subject->namespace,
            'type' => $subject->type,
            'external_id' => $subject->externalId,
        ];

        $contentSha = self::contentDigest($spaceId, $subjectPayload, $policyEpoch, $normalizedFeatures, $normalizedQuotas);
        $utc = new DateTimeZone('UTC');
        $payload = [
            'schema' => self::ENVELOPE_SCHEMA,
            'space_id' => $spaceId,
            'subject' => $subjectPayload,
            'policy_epoch' => $policyEpoch,
            'issued_at' => $issuedAt->setTimezone($utc)->format('Y-m-d\TH:i:s.u\Z'),
            'expires_at' => $expiresAt->setTimezone($utc)->format('Y-m-d\TH:i:s.u\Z'),
            'features' => $normalizedFeatures,
            'quotas' => $normalizedQuotas,
            'policy_content_sha256' => $contentSha,
        ];

        $canonicalJson = CanonicalJson::encode($payload);
        $decodedObj = json_decode($canonicalJson, flags: JSON_THROW_ON_ERROR);
        if (! $decodedObj instanceof stdClass) {
            throw new RuntimeException('Canonical snapshot JSON must decode as an object.');
        }
        $decodedPayload = [];
        foreach (array_keys($payload) as $key) {
            $decodedPayload[$key] = self::publicValue($decodedObj->{$key});
        }
        $signature = base64_encode(sodium_crypto_sign_detached($canonicalJson, $secretKey));
        [$merkleRoot, $merkleProofs] = self::buildMerkleTree($decodedObj);

        return new SignedSnapshot(
            self::ENVELOPE_SCHEMA,
            self::ALGORITHM,
            self::CANONICALIZATION,
            $keyId,
            $canonicalJson,
            $signature,
            $contentSha,
            $merkleRoot,
            $merkleProofs,
            $decodedPayload,
        );
    }

    /**
     * Compile and sign a canonical Plane C commercial entitlement snapshot (`entitlement.snapshot.v1`)
     * from an active bitemporal assignment revision, seat occupancy, storage gauge, and finite grants.
     *
     * Emits strictly Plane C fields (never Plane A/B or root `.axlic` envelope fields), canonicalized
     * with RFC 8785 JCS (UTF-16BE key sort, zero floats) and detached PureEdDSA Ed25519 service signature.
     *
     * @param  list<string>  $activeSlots
     * @param  array<string, mixed>  $quotas
     * @param  array<string, string>  $slotPaidThrough
     * @param  array<string, array<string, mixed>>  $features
     * @param  array<string, mixed>|null  $seatOccupancy
     * @param  array<string, mixed>|null  $storageGauge
     * @param  list<array<string, mixed>>|null  $finiteGrants
     * @param  array<string, mixed>  $metadata
     * @param  list<object>|null  $activeRevisions
     */
    public function exportCommercialSnapshot(
        string $spaceId,
        Ref $subject,
        string $assignmentRevisionId,
        int $policyEpoch,
        string $fundingMode,
        array $activeSlots,
        DateTimeImmutable $issuedAt,
        DateTimeImmutable $expiresAt,
        array $quotas,
        string $serviceKeyId,
        string $secretKey,
        ?string $paidThroughPeriod = null,
        array $slotPaidThrough = [],
        array $features = [],
        ?array $seatOccupancy = null,
        ?array $storageGauge = null,
        ?array $finiteGrants = null,
        array $metadata = [],
        ?array $activeRevisions = null,
    ): SignedSnapshot {
        $normalizedSpaceId = Ref::normalizeId($spaceId);
        $subjectRef = new SubjectRef(new Ref('tariffler', 'space', $normalizedSpaceId), $subject);
        $activeSlots = self::registry($metadata)->normalize($activeSlots);
        $syntheticBatch = new DecisionBatch($policyEpoch, $issuedAt, $issuedAt, []);
        $captured = $this->captureCommercialInputs(
            $subjectRef,
            $syntheticBatch,
            null,
            $assignmentRevisionId,
            $activeRevisions,
            $activeSlots,
            checkBatchEpoch: false,
            historical: false,
            loadActiveRevisions: false,
            readFiniteGrants: true,
        );
        if (is_string($captured)) {
            throw new RuntimeException($captured);
        }

        $authoritativeStorageGauge = $captured['storage_gauge'];
        if ($storageGauge !== null
            && CanonicalJson::encode(self::toCanonicalValue($storageGauge)) !== CanonicalJson::encode(self::toCanonicalValue($authoritativeStorageGauge))) {
            throw new InvalidArgumentException('Supplied storage_gauge does not match authoritative StorageGauge reading.');
        }

        $effectiveSeatOccupancy = $seatOccupancy;
        if ($this->seatOccupancyReader !== null) {
            $authoritativeSeats = ($this->seatOccupancyReader)($subjectRef, $syntheticBatch, null);
            if ($authoritativeSeats !== null) {
                if ($effectiveSeatOccupancy !== null
                    && CanonicalJson::encode(self::toCanonicalValue($effectiveSeatOccupancy)) !== CanonicalJson::encode(self::toCanonicalValue($authoritativeSeats))) {
                    throw new InvalidArgumentException('Supplied seat_occupancy does not match authoritative SeatOccupancy reading.');
                }
                $effectiveSeatOccupancy = $authoritativeSeats;
            }
        }

        $authoritativeFiniteGrants = $captured['finite_grants'];
        if ($finiteGrants !== null && $authoritativeFiniteGrants !== null
            && CanonicalJson::encode(self::toCanonicalValue($finiteGrants)) !== CanonicalJson::encode(self::toCanonicalValue($authoritativeFiniteGrants))) {
            throw new InvalidArgumentException('Supplied finite_grants does not match authoritative FiniteGrants reading.');
        }
        if (! array_key_exists('monthly_ai_credits_minor', $quotas)
            && $finiteGrants === null
            && ! array_key_exists('finite_grants', $quotas)) {
            throw new InvalidArgumentException('Plane C commercial snapshot quotas require [monthly_ai_credits_minor] as a non-negative 64-bit decimal string.');
        }

        self::assertSeparateStoreConsistency(
            $policyEpoch,
            $authoritativeStorageGauge,
            $effectiveSeatOccupancy,
            $authoritativeFiniteGrants,
        );

        $postDrift = $this->detectCapturedInputDrift($subjectRef, $syntheticBatch, $captured);
        if ($postDrift !== null) {
            throw new RuntimeException($postDrift);
        }

        return $this->signCommercialSnapshot(
            $normalizedSpaceId,
            $subject,
            $assignmentRevisionId,
            $policyEpoch,
            $fundingMode,
            $activeSlots,
            $issuedAt,
            $expiresAt,
            $quotas,
            $serviceKeyId,
            $secretKey,
            $paidThroughPeriod,
            $slotPaidThrough,
            $features,
            $effectiveSeatOccupancy,
            $authoritativeStorageGauge,
            $authoritativeFiniteGrants,
            $metadata,
            $activeRevisions,
        );
    }

    /**
     * Internal signing kernel called ONLY after authoritative StorageGauge (and optional SeatOccupancy /
     * FiniteGrants) readings have been resolved and cross-verified.
     *
     * @param  list<string>  $activeSlots
     * @param  array<string, mixed>  $quotas
     * @param  array<string, string>  $slotPaidThrough
     * @param  array<string, mixed>  $features
     * @param  array<string, mixed>|null  $seatOccupancy
     * @param  array<string, mixed>  $authoritativeStorageGauge
     * @param  list<array<string, mixed>>|null  $finiteGrants
     * @param  array<string, mixed>  $metadata
     * @param  list<object>|null  $activeRevisions
     */
    private function signCommercialSnapshot(
        string $spaceId,
        Ref $subject,
        string $assignmentRevisionId,
        int $policyEpoch,
        string $fundingMode,
        array $activeSlots,
        DateTimeImmutable $issuedAt,
        DateTimeImmutable $expiresAt,
        array $quotas,
        string $serviceKeyId,
        string $secretKey,
        ?string $paidThroughPeriod,
        array $slotPaidThrough,
        array $features,
        ?array $seatOccupancy,
        array $authoritativeStorageGauge,
        ?array $finiteGrants,
        array $metadata,
        ?array $activeRevisions = null,
        ?DateTimeImmutable $termAt = null,
        bool $verifyRevisionFundingMode = true,
        ?stdClass $preNormalizedQuotas = null,
    ): SignedSnapshot {
        $storageGauge = $authoritativeStorageGauge;
        self::assertSodium();
        if ($serviceKeyId === '' || $policyEpoch < 0 || $policyEpoch > self::MAX_SAFE_JCS_INT || $expiresAt <= $issuedAt) {
            throw new InvalidArgumentException('Snapshot requires a non-empty service key ID, safe non-negative policy_epoch, and expires_at > issued_at.');
        }
        if (strlen($secretKey) !== SODIUM_CRYPTO_SIGN_SECRETKEYBYTES) {
            throw new InvalidArgumentException('Ed25519 secret key length is invalid.');
        }

        $assignmentRevisionId = trim($assignmentRevisionId);
        if ($assignmentRevisionId === '') {
            throw new InvalidArgumentException('Plane C snapshot requires a non-empty assignment_revision_id.');
        }
        $assignmentRevisionId = Ref::normalizeId($assignmentRevisionId);
        self::assertFundingMode($fundingMode);

        $registry = self::registry($metadata);
        $normalizedPaidThrough = $paidThroughPeriod !== null ? self::normalizePeriod($paidThroughPeriod, 'paid_through_period') : null;
        $normalizedSlotPaidThrough = self::normalizeSlotPaidThrough($slotPaidThrough, $registry);

        self::validateCommercialIssuance(
            assignmentRevisionId: $assignmentRevisionId,
            fundingMode: $fundingMode,
            issuedAt: $issuedAt,
            termAt: $termAt ?? $issuedAt,
            normalizedPaidThrough: $normalizedPaidThrough,
            normalizedSlotPaidThrough: $normalizedSlotPaidThrough,
            activeSlots: $activeSlots,
            metadata: $metadata,
            activeRevisions: $activeRevisions,
            verifyRevisionFundingMode: $verifyRevisionFundingMode,
        );

        // Emit deterministic trf_rev_<ULID> on the wire for PostgreSQL UUID revision IDs
        // (matching AxlicIssuer / LegacyUuidBridge bijection) without weakening the strict schema.
        $wireRevisionId = Ref::isUuid($assignmentRevisionId)
            ? LegacyUuidBridge::toPrefixedUlid('assignment_revision', $assignmentRevisionId)
            : $assignmentRevisionId;

        $normalizedFeatures = self::normalizeFeatures($features);
        $normalizedQuotas = $preNormalizedQuotas ?? self::normalizeCommercialQuotas(
            $quotas,
            $seatOccupancy,
            $storageGauge,
            $finiteGrants,
            allowDerive: true,
            requireStorageGauge: true,
        );

        self::assertNoFloats($normalizedFeatures, 'features');
        self::assertNoFloats($normalizedQuotas, 'quotas');
        self::assertNoFloats($metadata, 'metadata');
        self::assertNoForbiddenEnvelopeKeys($normalizedFeatures);
        self::assertNoForbiddenEnvelopeKeys($normalizedQuotas);
        self::assertNoForbiddenEnvelopeKeys($metadata);

        $spaceId = Ref::normalizeId($spaceId);
        $subjectPayload = (object) [
            'namespace' => $subject->namespace,
            'type' => $subject->type,
            'external_id' => $subject->externalId,
        ];

        $commercialExtras = [
            'assignment_revision_id' => $wireRevisionId,
            'funding_mode' => $fundingMode,
            'active_slots' => $activeSlots,
        ];
        if ($normalizedPaidThrough !== null) {
            $commercialExtras['paid_through_period'] = $normalizedPaidThrough;
        }
        if ($normalizedSlotPaidThrough !== null) {
            $commercialExtras['slot_paid_through'] = $normalizedSlotPaidThrough;
        }
        if ($metadata !== []) {
            $commercialExtras['metadata'] = self::toCanonicalObject($metadata);
        }

        $contentSha = self::contentDigest(
            $spaceId,
            $subjectPayload,
            $policyEpoch,
            $normalizedFeatures,
            $normalizedQuotas,
            $commercialExtras,
        );

        $utc = new DateTimeZone('UTC');
        $payload = [
            'schema' => self::ENVELOPE_SCHEMA,
            'space_id' => $spaceId,
            'subject' => $subjectPayload,
            'assignment_revision_id' => $wireRevisionId,
            'policy_epoch' => $policyEpoch,
            'funding_mode' => $fundingMode,
            'active_slots' => $activeSlots,
            'issued_at' => $issuedAt->setTimezone($utc)->format('Y-m-d\TH:i:s.u\Z'),
            'expires_at' => $expiresAt->setTimezone($utc)->format('Y-m-d\TH:i:s.u\Z'),
            'features' => $normalizedFeatures,
            'quotas' => $normalizedQuotas,
            'policy_content_sha256' => $contentSha,
        ];
        if ($normalizedPaidThrough !== null) {
            $payload['paid_through_period'] = $normalizedPaidThrough;
        }
        if ($normalizedSlotPaidThrough !== null) {
            $payload['slot_paid_through'] = $normalizedSlotPaidThrough;
        }
        if ($metadata !== []) {
            $payload['metadata'] = self::toCanonicalObject($metadata);
        }

        // Expose signed metadata to the SDK's TarifflerSnapshotPayloadV1 parser.
        foreach (['product_code', 'edition', 'scope_key', 'scope_attrs'] as $field) {
            if (array_key_exists($field, $metadata)) {
                $payload[$field] = $field === 'scope_attrs' && (is_array($metadata[$field]) || $metadata[$field] instanceof stdClass)
                    ? self::toCanonicalObject(is_array($metadata[$field]) ? $metadata[$field] : get_object_vars($metadata[$field]))
                    : $metadata[$field];
            }
        }
        self::assertNoForbiddenEnvelopeKeys($payload);

        $canonicalJson = CanonicalJson::encode($payload);
        $decodedObj = json_decode($canonicalJson, flags: JSON_THROW_ON_ERROR);
        if (! $decodedObj instanceof stdClass) {
            throw new RuntimeException('Canonical snapshot JSON must decode as an object.');
        }
        $decodedPayload = [];
        foreach (array_keys($payload) as $key) {
            $decodedPayload[$key] = self::publicValue($decodedObj->{$key});
        }
        $signature = base64_encode(sodium_crypto_sign_detached($canonicalJson, $secretKey));
        [$merkleRoot, $merkleProofs] = self::buildMerkleTree($decodedObj);

        return new SignedSnapshot(
            self::ENVELOPE_SCHEMA,
            self::ALGORITHM,
            self::CANONICALIZATION,
            $serviceKeyId,
            $canonicalJson,
            $signature,
            $contentSha,
            $merkleRoot,
            $merkleProofs,
            $decodedPayload,
        );
    }

    /**
     * Authoritatively compile and sign a Plane C commercial entitlement snapshot (`entitlement.snapshot.v1`)
     * by evaluating active slots through DecideAccess, reading active bitemporal `trf_assignment_revisions`
     * from CatalogStore (when configured), and reading authoritative `StorageGauge` (plus optional
     * `SeatOccupancy` and `FiniteGrants` readers). Fails closed when no authoritative `StorageGauge`
     * source is available.
     *
     * @param  list<array<string, mixed>>|null  $finiteGrants
     * @param  array<string, mixed>|null  $seatOccupancy
     * @param  list<string>  $slotKeys
     * @param  array<string, mixed>  $context
     * @param  array<string, mixed>  $quotas
     * @param  array<string, string>  $slotPaidThrough
     * @param  array<string, mixed>  $metadata
     * @param  list<object>|null  $activeRevisions
     */
    public function exportCommercialBatch(
        SubjectRef $subject,
        string $serviceKeyId,
        string $secretKey,
        DateTimeImmutable $expiresAt,
        ?array $finiteGrants = null,
        ?array $seatOccupancy = null,
        array $slotKeys = [],
        array $context = [],
        array $quotas = [],
        ?string $paidThroughPeriod = null,
        array $slotPaidThrough = [],
        array $metadata = [],
        ?DateTimeImmutable $issuedAt = null,
        ?array $activeRevisions = null,
    ): SignedSnapshot {
        $registry = self::registry($metadata);
        $keysToEvaluate = $slotKeys === []
            ? $registry->keys
            : $registry->normalize($slotKeys);
        $serviceContext = $context['service_context'] ?? $context['serviceContext'] ?? null;
        if ($serviceContext !== null && ! is_string($serviceContext)) {
            throw new InvalidArgumentException('Context key [service_context] must be a string or null.');
        }

        $historical = self::isHistoricalContext($context);
        for ($attempt = 1; $attempt <= self::MAX_CONSISTENT_EXPORT_ATTEMPTS; $attempt++) {
            $batch = $this->decide->decideMany($subject, $keysToEvaluate, $context);
            $result = $this->tryExportCommercialFromBatch(
                subject: $subject,
                batch: $batch,
                assignmentRevisionId: null,
                fundingMode: null,
                serviceKeyId: $serviceKeyId,
                secretKey: $secretKey,
                expiresAt: $expiresAt,
                quotas: $quotas,
                paidThroughPeriod: $paidThroughPeriod,
                slotPaidThrough: $slotPaidThrough,
                seatOccupancy: $seatOccupancy,
                storageGauge: null,
                finiteGrants: $finiteGrants,
                metadata: $metadata,
                issuedAt: $issuedAt,
                activeRevisions: $activeRevisions,
                serviceContext: $serviceContext,
                historical: $historical,
                checkBatchEpoch: ! $historical,
            );
            if (is_string($result)) {
                if ($attempt === self::MAX_CONSISTENT_EXPORT_ATTEMPTS) {
                    throw new RuntimeException($result);
                }

                continue;
            }

            return $result;
        }

        throw new RuntimeException('Commercial snapshot export aborted after exhausting consistent boundary retries.');
    }

    /**
     * Export a Plane C commercial snapshot directly from a compiled DecisionBatch.
     *
     * Authoritatively derives (or strictly cross-verifies when supplied) `assignment_revision_id`,
     * `policy_epoch`, `funding_mode`, `active_slots`, and `quotas` against DecisionBatch provenance,
     * active bitemporal `trf_assignment_revisions`, and metering sources (`SeatOccupancy`,
     * `StorageGauge`, `FiniteGrants`). Rejects any mismatch instead of signing.
     *
     * @param  array<string, mixed>  $quotas
     * @param  array<string, string>  $slotPaidThrough
     * @param  array<string, mixed>|null  $seatOccupancy
     * @param  array<string, mixed>|null  $storageGauge
     * @param  list<array<string, mixed>>|null  $finiteGrants
     * @param  array<string, mixed>  $metadata
     * @param  list<object>|null  $activeRevisions
     */
    public function exportCommercialFromBatch(
        SubjectRef $subject,
        DecisionBatch $batch,
        ?string $assignmentRevisionId,
        ?string $fundingMode,
        string $serviceKeyId,
        string $secretKey,
        DateTimeImmutable $expiresAt,
        array $quotas = [],
        ?string $paidThroughPeriod = null,
        array $slotPaidThrough = [],
        ?array $seatOccupancy = null,
        ?array $storageGauge = null,
        ?array $finiteGrants = null,
        array $metadata = [],
        ?DateTimeImmutable $issuedAt = null,
        ?array $activeRevisions = null,
        ?string $serviceContext = null,
    ): SignedSnapshot {
        if ($batch->policyEpoch === null || $batch->policyEpoch < 0 || $batch->policyEpoch > self::MAX_SAFE_JCS_INT) {
            throw new InvalidArgumentException('Plane C snapshot requires a resolved non-negative DecisionBatch policy_epoch.');
        }

        $result = $this->tryExportCommercialFromBatch(
            subject: $subject,
            batch: $batch,
            assignmentRevisionId: $assignmentRevisionId,
            fundingMode: $fundingMode,
            serviceKeyId: $serviceKeyId,
            secretKey: $secretKey,
            expiresAt: $expiresAt,
            quotas: $quotas,
            paidThroughPeriod: $paidThroughPeriod,
            slotPaidThrough: $slotPaidThrough,
            seatOccupancy: $seatOccupancy,
            storageGauge: $storageGauge,
            finiteGrants: $finiteGrants,
            metadata: $metadata,
            issuedAt: $issuedAt,
            activeRevisions: $activeRevisions,
            serviceContext: $serviceContext,
            historical: false,
            checkBatchEpoch: false,
        );
        if (is_string($result)) {
            throw new RuntimeException($result);
        }

        return $result;
    }

    /**
     * @param  array<string, mixed>  $quotas
     * @param  array<string, string>  $slotPaidThrough
     * @param  array<string, mixed>|null  $seatOccupancy
     * @param  array<string, mixed>|null  $storageGauge
     * @param  list<array<string, mixed>>|null  $finiteGrants
     * @param  array<string, mixed>  $metadata
     * @param  list<object>|null  $activeRevisions
     * @return SignedSnapshot|string Returns SignedSnapshot on success or a drift reason string on boundary change.
     */
    private function tryExportCommercialFromBatch(
        SubjectRef $subject,
        DecisionBatch $batch,
        ?string $assignmentRevisionId,
        ?string $fundingMode,
        string $serviceKeyId,
        string $secretKey,
        DateTimeImmutable $expiresAt,
        array $quotas,
        ?string $paidThroughPeriod,
        array $slotPaidThrough,
        ?array $seatOccupancy,
        ?array $storageGauge,
        ?array $finiteGrants,
        array $metadata,
        ?DateTimeImmutable $issuedAt,
        ?array $activeRevisions,
        ?string $serviceContext,
        bool $historical,
        bool $checkBatchEpoch,
    ): SignedSnapshot|string {
        if ($batch->policyEpoch === null || $batch->policyEpoch < 0 || $batch->policyEpoch > self::MAX_SAFE_JCS_INT) {
            throw new InvalidArgumentException('Plane C snapshot requires a resolved non-negative DecisionBatch policy_epoch.');
        }

        // Phase 1: Capture boundary, active revisions, and catalog metering inside ONE consistent snapshot.
        $spaceId = Ref::normalizeId($subject->space->externalId);
        $shouldLoadRevisions = $activeRevisions === null && $this->catalog !== null;
        $preCapture = $this->withConsistentCatalogRead(function (?PostgresConnection $db) use (
            $subject,
            $batch,
            $spaceId,
            $serviceContext,
            $activeRevisions,
            $shouldLoadRevisions,
            $historical,
            $checkBatchEpoch,
        ): array|string {
            $startEpoch = null;
            if ($db !== null && self::isRealPostgres($db)) {
                $startEpoch = self::currentSpaceEpoch($db, $spaceId);
                if ($startEpoch === null) {
                    throw new InvalidArgumentException("Space [$spaceId] not found for snapshot export.");
                }
                if ($batch->policyEpoch > $startEpoch) {
                    throw new InvalidArgumentException("DecisionBatch policy_epoch [{$batch->policyEpoch}] exceeds current space policy_epoch [$startEpoch].");
                }
                if ($checkBatchEpoch && ! $historical && $startEpoch !== $batch->policyEpoch) {
                    return "Snapshot boundary changed before input capture: batch policy_epoch [{$batch->policyEpoch}], current [$startEpoch].";
                }
            }

            $resolvedRevisions = $shouldLoadRevisions && $this->catalog !== null
                ? $this->catalog->assignmentsAt(
                    $subject->space->externalId,
                    $subject->beneficiary,
                    $serviceContext,
                    $batch->effectiveAt,
                    $batch->policyEpoch,
                    $db,
                    includeFallback: true,
                )
                : $activeRevisions;

            return [
                'start_epoch' => $startEpoch,
                'active_revisions' => $resolvedRevisions,
            ];
        });
        if (is_string($preCapture)) {
            return $preCapture;
        }
        $activeRevisions = $preCapture['active_revisions'];
        $startEpoch = $preCapture['start_epoch'];
        $activeById = $activeRevisions !== null ? self::indexActiveRevisions($activeRevisions) : null;

        $features = [];
        $registry = self::registry($metadata);
        $activeSlots = [];
        /** @var array<string, true> $batchRevisionSet */
        $batchRevisionSet = [];
        /** @var array<string, true> $observedFundingModes */
        $observedFundingModes = [];
        $primaryRevisionId = null;
        $batchAiCreditsLimit = null;

        foreach ($batch->decisions as $featureKey => $decision) {
            $keyStr = (string) $featureKey;
            if ($decision->policyEpoch !== null && $decision->policyEpoch !== $batch->policyEpoch) {
                throw new InvalidArgumentException("Decision [$keyStr] policy_epoch [{$decision->policyEpoch}] does not match DecisionBatch policy_epoch [{$batch->policyEpoch}].");
            }

            $limitMinor = $decision->limitMinor;
            if ($decision->ruleState === RuleState::Unlimited) {
                $limitMinor = null;
            }
            self::assertLimit($limitMinor);
            $features[$keyStr] = [
                'outcome' => $decision->outcome->value,
                'reason' => $decision->reason->value,
                'rule_state' => $decision->ruleState?->value,
                'limit_minor' => $limitMinor,
                'attributes' => $decision->attributes,
            ];

            if ($decision->outcome !== DecisionOutcome::Allow) {
                continue;
            }

            $decisionRevId = $decision->assignmentRevisionId !== null ? trim($decision->assignmentRevisionId) : '';
            if ($decisionRevId === '') {
                throw new InvalidArgumentException("Allowed decision [$keyStr] is missing authoritative assignment_revision_id provenance.");
            }
            $decisionRevId = Ref::normalizeId($decisionRevId);

            if ($decision->fundingMode === null || $decision->fundingMode === FundingMode::None) {
                throw new InvalidArgumentException("Allowed decision [$keyStr] is missing authoritative commercial funding_mode provenance.");
            }

            if ($activeById !== null) {
                if (! array_key_exists($decisionRevId, $activeById)) {
                    throw new InvalidArgumentException("Decision [$keyStr] references assignment_revision_id [$decisionRevId] which is not active in bitemporal trf_assignment_revisions.");
                }
                $activeRow = $activeById[$decisionRevId];
                if (property_exists($activeRow, 'assignment_id') && is_string($activeRow->assignment_id) && $decision->assignmentId !== null
                    && Ref::normalizeId($activeRow->assignment_id) !== $decision->assignmentId) {
                    throw new InvalidArgumentException("Decision [$keyStr] assignment_id [{$decision->assignmentId}] does not match active bitemporal revision [$decisionRevId].");
                }
                if (property_exists($activeRow, 'plan_version_id') && is_string($activeRow->plan_version_id) && $decision->planVersionId !== null
                    && Ref::normalizeId($activeRow->plan_version_id) !== $decision->planVersionId) {
                    throw new InvalidArgumentException("Decision [$keyStr] plan_version_id [{$decision->planVersionId}] does not match active bitemporal revision [$decisionRevId].");
                }
                if ($decision->fundingMode !== FundingMode::Delegated
                    && property_exists($activeRow, 'funding_mode') && is_string($activeRow->funding_mode)
                    && $activeRow->funding_mode !== $decision->fundingMode->value) {
                    throw new InvalidArgumentException("Decision [$keyStr] funding_mode [{$decision->fundingMode->value}] does not match active bitemporal revision [$decisionRevId] funding_mode [{$activeRow->funding_mode}].");
                }
            }

            $batchRevisionSet[$decisionRevId] = true;
            $observedFundingModes[$decision->fundingMode->value] = true;

            $canonicalSlot = $registry->lookup($keyStr);
            if ($canonicalSlot === null && SlotRegistry::isProductSlot($keyStr)) {
                throw new InvalidArgumentException("Unregistered slot identifier [$keyStr].");
            }
            if ($canonicalSlot !== null) {
                $activeSlots[] = $canonicalSlot;
                if ($canonicalSlot === $registry->coreSlot) {
                    $primaryRevisionId = $decisionRevId;
                }
                if ($canonicalSlot === SlotRegistry::SLOT_ADDON_AI_AUTOPILOT
                    && $decision->ruleState === RuleState::Limited
                    && $limitMinor !== null) {
                    self::assertInt64String($limitMinor, 'addon:ai_autopilot.limit_minor');
                    $batchAiCreditsLimit = $limitMinor;
                }
            }
        }

        $activeSlots = $registry->normalize($activeSlots);
        $candidateRevisionIds = array_keys($batchRevisionSet);
        sort($candidateRevisionIds, SORT_STRING);
        if ($candidateRevisionIds === []) {
            if ($activeById === null || $activeById === []) {
                throw new InvalidArgumentException('Plane C snapshot requires at least one authoritative active assignment revision in DecisionBatch or active bitemporal revisions.');
            }
            $candidateRevisionIds = array_keys($activeById);
            sort($candidateRevisionIds, SORT_STRING);
        }

        if ($assignmentRevisionId !== null) {
            $callerRevId = trim($assignmentRevisionId);
            if ($callerRevId === '') {
                throw new InvalidArgumentException('Plane C snapshot requires a non-empty assignment_revision_id.');
            }
            $callerRevId = Ref::normalizeId($callerRevId);
            if (! in_array($callerRevId, $candidateRevisionIds, true)) {
                throw new InvalidArgumentException("Supplied assignment_revision_id [$callerRevId] does not match authoritative DecisionBatch / active bitemporal revision(s).");
            }
            $resolvedRevisionId = $callerRevId;
        } else {
            $resolvedRevisionId = $primaryRevisionId ?? $candidateRevisionIds[0];
        }

        $derivedFundingMode = $observedFundingModes !== []
            ? self::deriveCommercialFundingMode($observedFundingModes)
            : ($activeById !== null ? self::deriveFundingModeFromRevisions($activeById) : null);

        if ($derivedFundingMode === null) {
            throw new InvalidArgumentException('Cannot derive commercial funding_mode from authoritative DecisionBatch or active bitemporal revisions.');
        }
        if ($fundingMode !== null) {
            self::assertFundingMode($fundingMode);
            if ($fundingMode !== $derivedFundingMode) {
                throw new InvalidArgumentException("Supplied funding_mode [$fundingMode] does not match authoritative funding_mode [$derivedFundingMode].");
            }
            $resolvedFundingMode = $fundingMode;
        } else {
            $resolvedFundingMode = $derivedFundingMode;
        }

        $shouldReadFiniteGrants = $this->finiteGrantsReader !== null;
        if (! $shouldReadFiniteGrants && $batchAiCreditsLimit === null) {
            $callerCredits = $quotas['monthly_ai_credits_minor'] ?? null;
            $hasCallerFiniteGrants = $finiteGrants !== null || array_key_exists('finite_grants', $quotas);
            $shouldReadFiniteGrants = $hasCallerFiniteGrants || ($callerCredits !== null && $callerCredits !== '0');
        }

        $captured = $this->captureCommercialInputs(
            $subject,
            $batch,
            $serviceContext,
            $resolvedRevisionId,
            $activeRevisions,
            $activeSlots,
            checkBatchEpoch: $checkBatchEpoch,
            historical: $historical,
            loadActiveRevisions: false,
            readFiniteGrants: $shouldReadFiniteGrants,
            expectedStartEpoch: $startEpoch,
        );
        if (is_string($captured)) {
            return $captured;
        }

        $authoritativeStorageGauge = $captured['storage_gauge'];
        if ($storageGauge !== null
            && CanonicalJson::encode(self::toCanonicalValue($storageGauge)) !== CanonicalJson::encode(self::toCanonicalValue($authoritativeStorageGauge))) {
            throw new InvalidArgumentException('Supplied storage_gauge does not match authoritative StorageGauge reading.');
        }

        $effectiveSeatOccupancy = $seatOccupancy;
        if ($this->seatOccupancyReader !== null) {
            $authoritativeSeats = ($this->seatOccupancyReader)($subject, $batch, $serviceContext);
            if ($authoritativeSeats !== null) {
                if ($effectiveSeatOccupancy !== null
                    && CanonicalJson::encode(self::toCanonicalValue($effectiveSeatOccupancy)) !== CanonicalJson::encode(self::toCanonicalValue($authoritativeSeats))) {
                    throw new InvalidArgumentException('Supplied seat_occupancy does not match authoritative SeatOccupancy reading.');
                }
                $effectiveSeatOccupancy = $authoritativeSeats;
            }
        }

        $effectiveFiniteGrants = $finiteGrants;
        if ($shouldReadFiniteGrants) {
            $authoritativeGrants = $captured['finite_grants'];
            if ($authoritativeGrants === null) {
                throw new InvalidArgumentException('Authoritative FiniteGrants reader returned null; caller-supplied finite_grants or monthly_ai_credits_minor cannot be signed without authoritative FiniteGrants reading.');
            }
            if ($effectiveFiniteGrants !== null
                && CanonicalJson::encode(self::toCanonicalValue($effectiveFiniteGrants)) !== CanonicalJson::encode(self::toCanonicalValue($authoritativeGrants))) {
                throw new InvalidArgumentException('Supplied finite_grants does not match authoritative FiniteGrants reading.');
            }
            $effectiveFiniteGrants = $authoritativeGrants;
        }

        self::assertSeparateStoreConsistency(
            $batch->policyEpoch,
            $authoritativeStorageGauge,
            $effectiveSeatOccupancy,
            $effectiveFiniteGrants,
        );

        $postDrift = $this->detectCapturedInputDrift($subject, $batch, $captured);
        if ($postDrift !== null) {
            return $postDrift;
        }

        $effectiveQuotas = $quotas;
        if ($batchAiCreditsLimit !== null) {
            if (! array_key_exists('monthly_ai_credits_minor', $effectiveQuotas) && $effectiveFiniteGrants === null) {
                $effectiveQuotas['monthly_ai_credits_minor'] = $batchAiCreditsLimit;
            }
        }

        $validatedQuotas = self::normalizeCommercialQuotas(
            $effectiveQuotas,
            $effectiveSeatOccupancy,
            $authoritativeStorageGauge,
            $effectiveFiniteGrants,
            allowDerive: true,
            requireStorageGauge: true,
        );
        if ($batchAiCreditsLimit !== null) {
            /** @var string $resolvedCredits */
            $resolvedCredits = $validatedQuotas->monthly_ai_credits_minor;
            if ($resolvedCredits !== $batchAiCreditsLimit) {
                throw new InvalidArgumentException("Commercial quota [monthly_ai_credits_minor] ($resolvedCredits) does not match DecisionBatch limit_minor ($batchAiCreditsLimit) for addon:ai_autopilot.");
            }
        }

        return $this->signCommercialSnapshot(
            $subject->space->externalId,
            $subject->beneficiary,
            $resolvedRevisionId,
            $batch->policyEpoch,
            $resolvedFundingMode,
            $activeSlots,
            $issuedAt ?? $batch->knownAt,
            $expiresAt,
            $effectiveQuotas,
            $serviceKeyId,
            $secretKey,
            $paidThroughPeriod,
            $slotPaidThrough,
            $features,
            $effectiveSeatOccupancy,
            $authoritativeStorageGauge,
            $effectiveFiniteGrants,
            $metadata,
            activeRevisions: $activeRevisions,
            termAt: $batch->effectiveAt,
            verifyRevisionFundingMode: false,
            preNormalizedQuotas: $validatedQuotas,
        );
    }

    /**
     * Resolve authoritative StorageGauge data from the configured reader or CatalogStore database.
     *
     * Never accepts caller-supplied quotas as a substitute for an authoritative StorageGauge read.
     *
     * @param  list<object>|null  $activeRevisions
     * @param  list<string>  $activeSlots
     * @return array{reading: array<string, mixed>, meter_id: ?string, pool_id: ?string}
     */
    private function resolveAuthoritativeStorageGaugeFromCatalog(
        ?PostgresConnection $db,
        SubjectRef $subject,
        DecisionBatch $batch,
        ?string $assignmentRevisionId = null,
        ?array $activeRevisions = null,
        array $activeSlots = [],
    ): array {
        if ($db !== null && $this->catalog !== null) {
            $spaceId = Ref::normalizeId($subject->space->externalId);
            $beneficiaryKey = $subject->beneficiary->key();
            try {
                $pool = $this->resolveAuthoritativePoolFromCatalog(
                    $db,
                    $spaceId,
                    $subject,
                    $batch,
                    'storage_gauge',
                    $assignmentRevisionId,
                    $activeRevisions,
                    $activeSlots,
                );

                if ($pool !== null && isset($pool->granted)) {
                    self::assertInt64String($pool->granted, 'storage_gauge.max_storage_bytes');
                    $reading = ['max_storage_bytes' => $pool->granted];

                    $usedBytes = null;
                    if (isset($pool->meter_id)) {
                        $effectiveAt = CatalogStore::timestamp($batch->effectiveAt);
                        /** @var object{byte_level?: ?string}|null $latestGauge */
                        $latestGauge = $db->table('trf_gauge_samples')
                            ->where('space_id', $spaceId)
                            ->where('meter_id', $pool->meter_id)
                            ->where('series_ref', $beneficiaryKey)
                            ->where('state', 'active')
                            ->where('event_at', '<=', $effectiveAt)
                            ->whereNotExists(static function (Builder $child): void {
                                $child->from('trf_gauge_samples as successor')
                                    ->whereColumn('successor.space_id', 'trf_gauge_samples.space_id')
                                    ->whereColumn('successor.predecessor_id', 'trf_gauge_samples.id');
                            })
                            ->orderByDesc('event_at')
                            ->orderByDesc('observation_seq')
                            ->orderByDesc('input_partition')
                            ->first(['byte_level']);
                        if ($latestGauge !== null && isset($latestGauge->byte_level)) {
                            $usedBytes = $latestGauge->byte_level;
                        } else {
                            // Never leak current live trf_pool_balances.used into a historical snapshot
                            // when gauge samples exist for this series after effectiveAt.
                            $hasAnyGaugeSample = $db->table('trf_gauge_samples')
                                ->where('space_id', $spaceId)
                                ->where('meter_id', $pool->meter_id)
                                ->where('series_ref', $beneficiaryKey)
                                ->exists();
                            if (! $hasAnyGaugeSample && isset($pool->used)) {
                                $usedBytes = $pool->used;
                            }
                        }
                    } elseif (isset($pool->used)) {
                        $usedBytes = $pool->used;
                    }

                    if ($usedBytes !== null) {
                        self::assertInt64String($usedBytes, 'storage_gauge.used_bytes');
                        $reading['used_bytes'] = $usedBytes;
                    }

                    return [
                        'reading' => $reading,
                        'meter_id' => isset($pool->meter_id) ? $pool->meter_id : null,
                        'pool_id' => isset($pool->pool_id) ? $pool->pool_id : null,
                    ];
                }
            } catch (InvalidArgumentException $e) {
                throw $e;
            } catch (Throwable $e) {
                throw new InvalidArgumentException(
                    'Unable to read authoritative StorageGauge from CatalogStore: '.$e->getMessage(),
                    previous: $e,
                );
            }
        }

        throw new InvalidArgumentException(
            'Plane C commercial snapshot requires an authoritative StorageGauge reader; caller-supplied max_storage_bytes cannot be signed without reading StorageGauge.',
        );
    }

    /**
     * Resolve authoritative FiniteGrants data from the CatalogStore database.
     *
     * Fails closed when no authoritative FiniteGrants source is available.
     *
     * @param  list<object>|null  $activeRevisions
     * @param  list<string>  $activeSlots
     * @return array{reading: list<array<string, mixed>>, pool_id: ?string}
     */
    private function resolveAuthoritativeFiniteGrantsFromCatalog(
        ?PostgresConnection $db,
        SubjectRef $subject,
        DecisionBatch $batch,
        ?string $assignmentRevisionId = null,
        ?array $activeRevisions = null,
        array $activeSlots = [],
    ): array {
        if ($db !== null && $this->catalog !== null) {
            $spaceId = Ref::normalizeId($subject->space->externalId);
            try {
                $pool = $this->resolveAuthoritativePoolFromCatalog(
                    $db,
                    $spaceId,
                    $subject,
                    $batch,
                    'finite_grants',
                    $assignmentRevisionId,
                    $activeRevisions,
                    $activeSlots,
                );

                if ($pool !== null && isset($pool->pool_id)) {
                    $effectiveAt = CatalogStore::timestamp($batch->effectiveAt);
                    /** @var list<object{id?: string, granted?: string, held?: string, used?: string, expired?: string, frozen?: string}> $grantRows */
                    $grantRows = $db->table('trf_grants')
                        ->where('space_id', $spaceId)
                        ->where('pool_id', $pool->pool_id)
                        ->where('starts_at', '<=', $effectiveAt)
                        ->where(static function (Builder $q) use ($effectiveAt): void {
                            $q->whereNull('expires_at')
                                ->orWhere('expires_at', '>', $effectiveAt);
                        })
                        ->where(static function (Builder $q) use ($effectiveAt): void {
                            $q->whereNull('voided_at')
                                ->orWhere('voided_at', '>', $effectiveAt);
                        })
                        ->orderBy('priority')
                        ->orderByRaw('expires_at ASC NULLS LAST')
                        ->orderBy('created_at')
                        ->orderBy('id')
                        ->get(['id', 'granted', 'held', 'used', 'expired', 'frozen'])
                        ->all();

                    $grantIds = [];
                    foreach ($grantRows as $row) {
                        if (isset($row->id, $row->granted)) {
                            $grantIds[] = $row->id;
                        }
                    }

                    /** @var array<string, array{granted: string, held: string, used: string, expired: string, frozen: string, has_issuance: bool}> $movementsUpToByGrant */
                    $movementsUpToByGrant = [];
                    /** @var array<string, array{granted: string, held: string, used: string, expired: string, frozen: string}> $futureMovementsByGrant */
                    $futureMovementsByGrant = [];

                    if ($grantIds !== []) {
                        /** @var list<object{grant_id?: string, kind?: string, delta_granted?: string|int|null, delta_held?: string|int|null, delta_used?: string|int|null, delta_expired?: string|int|null, delta_frozen?: string|int|null}> $movementsUpTo */
                        $movementsUpTo = $db->table('trf_movements')
                            ->where('space_id', $spaceId)
                            ->where('pool_id', $pool->pool_id)
                            ->whereIn('grant_id', $grantIds)
                            ->where('effective_at', '<=', $effectiveAt)
                            ->get(['grant_id', 'kind', 'delta_granted', 'delta_held', 'delta_used', 'delta_expired', 'delta_frozen'])
                            ->all();

                        foreach ($movementsUpTo as $movement) {
                            if (! isset($movement->grant_id)) {
                                continue;
                            }
                            $grantId = $movement->grant_id;
                            $deltaGranted = self::normalizeMovementDelta($movement->delta_granted ?? null, 'finite_grants.delta_granted');
                            $deltaHeld = self::normalizeMovementDelta($movement->delta_held ?? null, 'finite_grants.delta_held');
                            $deltaUsed = self::normalizeMovementDelta($movement->delta_used ?? null, 'finite_grants.delta_used');
                            $deltaExpired = self::normalizeMovementDelta($movement->delta_expired ?? null, 'finite_grants.delta_expired');
                            $deltaFrozen = self::normalizeMovementDelta($movement->delta_frozen ?? null, 'finite_grants.delta_frozen');

                            $acc = $movementsUpToByGrant[$grantId] ?? [
                                'granted' => '0',
                                'held' => '0',
                                'used' => '0',
                                'expired' => '0',
                                'frozen' => '0',
                                'has_issuance' => false,
                            ];
                            $acc['granted'] = self::addSignedDecimalStrings($acc['granted'], $deltaGranted, 'finite_grants.limit_minor');
                            $acc['held'] = self::addSignedDecimalStrings($acc['held'], $deltaHeld, 'finite_grants.held');
                            $acc['used'] = self::addSignedDecimalStrings($acc['used'], $deltaUsed, 'finite_grants.used_minor');
                            $acc['expired'] = self::addSignedDecimalStrings($acc['expired'], $deltaExpired, 'finite_grants.expired');
                            $acc['frozen'] = self::addSignedDecimalStrings($acc['frozen'], $deltaFrozen, 'finite_grants.frozen');
                            if (in_array($movement->kind ?? null, ['grant_issue', 'transfer_in'], true)
                                || (! str_starts_with($deltaGranted, '-') && $deltaGranted !== '0')) {
                                $acc['has_issuance'] = true;
                            }
                            $movementsUpToByGrant[$grantId] = $acc;
                        }

                        $grantsWithoutIssuance = [];
                        foreach ($grantIds as $grantId) {
                            if (! ($movementsUpToByGrant[$grantId]['has_issuance'] ?? false)) {
                                $grantsWithoutIssuance[] = $grantId;
                            }
                        }

                        if ($grantsWithoutIssuance !== []) {
                            /** @var list<object{grant_id?: string, delta_granted?: string|int|null, delta_held?: string|int|null, delta_used?: string|int|null, delta_expired?: string|int|null, delta_frozen?: string|int|null}> $futureMovements */
                            $futureMovements = $db->table('trf_movements')
                                ->where('space_id', $spaceId)
                                ->where('pool_id', $pool->pool_id)
                                ->whereIn('grant_id', $grantsWithoutIssuance)
                                ->where('effective_at', '>', $effectiveAt)
                                ->get(['grant_id', 'delta_granted', 'delta_held', 'delta_used', 'delta_expired', 'delta_frozen'])
                                ->all();

                            foreach ($futureMovements as $movement) {
                                if (! isset($movement->grant_id)) {
                                    continue;
                                }
                                $grantId = $movement->grant_id;
                                $acc = $futureMovementsByGrant[$grantId] ?? [
                                    'granted' => '0',
                                    'held' => '0',
                                    'used' => '0',
                                    'expired' => '0',
                                    'frozen' => '0',
                                ];
                                $acc['granted'] = self::addSignedDecimalStrings($acc['granted'], self::normalizeMovementDelta($movement->delta_granted ?? null, 'finite_grants.delta_granted'), 'finite_grants.limit_minor');
                                $acc['held'] = self::addSignedDecimalStrings($acc['held'], self::normalizeMovementDelta($movement->delta_held ?? null, 'finite_grants.delta_held'), 'finite_grants.held');
                                $acc['used'] = self::addSignedDecimalStrings($acc['used'], self::normalizeMovementDelta($movement->delta_used ?? null, 'finite_grants.delta_used'), 'finite_grants.used_minor');
                                $acc['expired'] = self::addSignedDecimalStrings($acc['expired'], self::normalizeMovementDelta($movement->delta_expired ?? null, 'finite_grants.delta_expired'), 'finite_grants.expired');
                                $acc['frozen'] = self::addSignedDecimalStrings($acc['frozen'], self::normalizeMovementDelta($movement->delta_frozen ?? null, 'finite_grants.delta_frozen'), 'finite_grants.frozen');
                                $futureMovementsByGrant[$grantId] = $acc;
                            }
                        }
                    }

                    $grants = [];
                    foreach ($grantRows as $row) {
                        if (! isset($row->id, $row->granted)) {
                            continue;
                        }

                        if (($movementsUpToByGrant[$row->id]['has_issuance'] ?? false) === true) {
                            $atEffective = $movementsUpToByGrant[$row->id];
                            $granted = $atEffective['granted'];
                            $held = $atEffective['held'];
                            $used = $atEffective['used'];
                            $expired = $atEffective['expired'];
                            $frozen = $atEffective['frozen'];
                        } else {
                            $future = $futureMovementsByGrant[$row->id] ?? [
                                'granted' => '0',
                                'held' => '0',
                                'used' => '0',
                                'expired' => '0',
                                'frozen' => '0',
                            ];
                            $granted = self::subtractSignedDecimalStrings($row->granted, $future['granted'], 'finite_grants.limit_minor');
                            $held = self::subtractSignedDecimalStrings($row->held ?? '0', $future['held'], 'finite_grants.held');
                            $used = self::subtractSignedDecimalStrings($row->used ?? '0', $future['used'], 'finite_grants.used_minor');
                            $expired = self::subtractSignedDecimalStrings($row->expired ?? '0', $future['expired'], 'finite_grants.expired');
                            $frozen = self::subtractSignedDecimalStrings($row->frozen ?? '0', $future['frozen'], 'finite_grants.frozen');
                        }

                        self::assertInt64String($granted, 'finite_grants.limit_minor');
                        self::assertInt64String($held, 'finite_grants.held');
                        self::assertInt64String($used, 'finite_grants.used_minor');
                        self::assertInt64String($expired, 'finite_grants.expired');
                        self::assertInt64String($frozen, 'finite_grants.frozen');
                        $consumed = self::addInt64Strings(
                            self::addInt64Strings(
                                self::addInt64Strings($held, $used, 'finite_grants.used_minor'),
                                $expired,
                                'finite_grants.expired',
                            ),
                            $frozen,
                            'finite_grants.frozen',
                        );
                        $remaining = self::subtractInt64Strings($granted, $consumed, 'finite_grants.remaining_minor');
                        $grants[] = [
                            'grant_id' => $row->id,
                            'limit_minor' => $granted,
                            'remaining_minor' => $remaining,
                        ];
                    }

                    return [
                        'reading' => $grants,
                        'pool_id' => $pool->pool_id,
                    ];
                }
            } catch (InvalidArgumentException $e) {
                throw $e;
            } catch (Throwable $e) {
                throw new InvalidArgumentException(
                    'Unable to read authoritative FiniteGrants from CatalogStore: '.$e->getMessage(),
                    previous: $e,
                );
            }
        }

        throw new InvalidArgumentException(
            'Plane C commercial snapshot requires an authoritative FiniteGrants reader; caller-supplied finite_grants or monthly_ai_credits_minor cannot be signed without reading FiniteGrants.',
        );
    }

    /**
     * Capture commercial metering inputs and their boundary version from one consistent catalog read.
     * External readers run after the catalog snapshot closes so concurrent DB commits can be detected
     * during pre-issuance verification without holding idle-in-transaction locks.
     *
     * @param  list<object>|null  $activeRevisions
     * @param  list<string>  $activeSlots
     * @return array{
     *     start_epoch: ?int,
     *     assignment_revision_id: ?string,
     *     revision_fingerprint: ?string,
     *     storage_gauge: array<string, mixed>,
     *     finite_grants: ?list<array<string, mixed>>,
     *     storage_meter_id: ?string,
     *     storage_pool_id: ?string,
     *     grants_pool_id: ?string,
     *     meter_fingerprint: ?string
     * }|string
     */
    private function captureCommercialInputs(
        SubjectRef $subject,
        DecisionBatch $batch,
        ?string $serviceContext,
        ?string $assignmentRevisionId,
        ?array $activeRevisions,
        array $activeSlots,
        bool $checkBatchEpoch,
        bool $historical,
        bool $loadActiveRevisions,
        bool $readFiniteGrants,
        ?int $expectedStartEpoch = null,
    ): array|string {
        $spaceId = Ref::normalizeId($subject->space->externalId);
        $beneficiaryKey = $subject->beneficiary->key();
        $batchEpoch = $batch->policyEpoch ?? 0;
        unset($loadActiveRevisions);

        /** @var array{start_epoch: ?int, revision_fingerprint: ?string, storage_gauge: ?array<string, mixed>, finite_grants: ?list<array<string, mixed>>, storage_meter_id: ?string, storage_pool_id: ?string, grants_pool_id: ?string, meter_fingerprint: ?string}|string $catalogCapture */
        $catalogCapture = $this->withConsistentCatalogRead(function (?PostgresConnection $db) use (
            $subject,
            $batch,
            $spaceId,
            $beneficiaryKey,
            $batchEpoch,
            $assignmentRevisionId,
            $activeRevisions,
            $activeSlots,
            $checkBatchEpoch,
            $historical,
            $readFiniteGrants,
            $expectedStartEpoch,
        ): array|string {
            $startEpoch = null;
            if ($db !== null && self::isRealPostgres($db)) {
                $startEpoch = self::currentSpaceEpoch($db, $spaceId);
                if ($startEpoch === null) {
                    throw new InvalidArgumentException("Space [$spaceId] not found for snapshot export.");
                }
                if ($batchEpoch > $startEpoch) {
                    throw new InvalidArgumentException("Snapshot policy_epoch [$batchEpoch] exceeds current space policy_epoch [$startEpoch].");
                }
                if ($expectedStartEpoch !== null && $startEpoch !== $expectedStartEpoch) {
                    return "Snapshot boundary changed during input capture: expected policy_epoch [$expectedStartEpoch], current [$startEpoch].";
                }
                if ($checkBatchEpoch && ! $historical && $startEpoch !== $batchEpoch) {
                    return "Snapshot boundary changed before input capture: batch policy_epoch [$batchEpoch], current [$startEpoch].";
                }
            }

            $catalogStorage = null;
            $storageMeterId = null;
            $storagePoolId = null;
            if ($this->storageGaugeReader === null) {
                $resolvedStorage = $this->resolveAuthoritativeStorageGaugeFromCatalog(
                    $db,
                    $subject,
                    $batch,
                    $assignmentRevisionId,
                    $activeRevisions,
                    $activeSlots,
                );
                $catalogStorage = $resolvedStorage['reading'];
                $storageMeterId = $resolvedStorage['meter_id'];
                $storagePoolId = $resolvedStorage['pool_id'];
            }

            $catalogGrants = null;
            $grantsPoolId = null;
            if ($readFiniteGrants && $this->finiteGrantsReader === null) {
                $resolvedGrants = $this->resolveAuthoritativeFiniteGrantsFromCatalog(
                    $db,
                    $subject,
                    $batch,
                    $assignmentRevisionId,
                    $activeRevisions,
                    $activeSlots,
                );
                $catalogGrants = $resolvedGrants['reading'];
                $grantsPoolId = $resolvedGrants['pool_id'];
            }

            $meterFingerprint = null;
            if ($db !== null && self::isRealPostgres($db) && ($storageMeterId !== null || $storagePoolId !== null || $grantsPoolId !== null)) {
                $meterFingerprint = self::meterSourceFingerprint(
                    $db,
                    $spaceId,
                    $beneficiaryKey,
                    $batch->effectiveAt,
                    $storageMeterId,
                    $storagePoolId,
                    $grantsPoolId,
                );
            }

            $revisionFingerprint = null;
            if ($db !== null && self::isRealPostgres($db) && $assignmentRevisionId !== null) {
                $revisionFingerprint = self::revisionSourceFingerprint(
                    $db,
                    $spaceId,
                    $assignmentRevisionId,
                    $batch->effectiveAt,
                    $batchEpoch,
                );
            }

            return [
                'start_epoch' => $startEpoch,
                'revision_fingerprint' => $revisionFingerprint,
                'storage_gauge' => $catalogStorage,
                'finite_grants' => $catalogGrants,
                'storage_meter_id' => $storageMeterId,
                'storage_pool_id' => $storagePoolId,
                'grants_pool_id' => $grantsPoolId,
                'meter_fingerprint' => $meterFingerprint,
            ];
        });

        if (is_string($catalogCapture)) {
            return $catalogCapture;
        }

        if ($this->storageGaugeReader !== null) {
            $reading = ($this->storageGaugeReader)($subject, $batch, $serviceContext);
            if ($reading === [] || ! array_key_exists('max_storage_bytes', $reading) || ! is_string($reading['max_storage_bytes'])) {
                throw new InvalidArgumentException('Authoritative StorageGauge reader must return a 64-bit decimal string [max_storage_bytes].');
            }
            self::assertInt64String($reading['max_storage_bytes'], 'storage_gauge.max_storage_bytes');
            $storageGauge = $reading;
        } else {
            /** @var array<string, mixed> $storageGauge */
            $storageGauge = $catalogCapture['storage_gauge'];
        }

        $finiteGrants = $catalogCapture['finite_grants'];
        if ($readFiniteGrants && $this->finiteGrantsReader !== null) {
            $reading = ($this->finiteGrantsReader)($subject, $batch, $serviceContext);
            if ($reading === null) {
                throw new InvalidArgumentException(
                    'Authoritative FiniteGrants reader returned null; caller-supplied finite_grants or monthly_ai_credits_minor cannot be signed without authoritative FiniteGrants reading.',
                );
            }
            $finiteGrants = $reading;
        }

        return [
            'start_epoch' => $catalogCapture['start_epoch'],
            'assignment_revision_id' => $assignmentRevisionId,
            'revision_fingerprint' => $catalogCapture['revision_fingerprint'],
            'storage_gauge' => $storageGauge,
            'finite_grants' => $finiteGrants,
            'storage_meter_id' => $catalogCapture['storage_meter_id'],
            'storage_pool_id' => $catalogCapture['storage_pool_id'],
            'grants_pool_id' => $catalogCapture['grants_pool_id'],
            'meter_fingerprint' => $catalogCapture['meter_fingerprint'],
        ];
    }

    /**
     * Re-verify the space policy_epoch and catalog metering version right before signing.
     *
     * @param  array{
     *     start_epoch: ?int,
     *     assignment_revision_id: ?string,
     *     revision_fingerprint: ?string,
     *     storage_gauge: array<string, mixed>,
     *     finite_grants: ?list<array<string, mixed>>,
     *     storage_meter_id: ?string,
     *     storage_pool_id: ?string,
     *     grants_pool_id: ?string,
     *     meter_fingerprint: ?string
     * }  $captured
     */
    private function detectCapturedInputDrift(SubjectRef $subject, DecisionBatch $batch, array $captured): ?string
    {
        if ($this->catalog === null || $captured['start_epoch'] === null) {
            return null;
        }
        $db = $this->catalog->connection();
        if (! self::isRealPostgres($db)) {
            return null;
        }
        $spaceId = Ref::normalizeId($subject->space->externalId);
        $endEpoch = self::currentSpaceEpoch($db, $spaceId);
        if ($endEpoch === null || $endEpoch !== $captured['start_epoch']) {
            $endLabel = $endEpoch === null ? 'missing' : (string) $endEpoch;

            return "Snapshot boundary changed during export: expected policy_epoch [{$captured['start_epoch']}], current [$endLabel].";
        }
        if ($captured['revision_fingerprint'] !== null && $captured['assignment_revision_id'] !== null) {
            $endRevisionFingerprint = self::revisionSourceFingerprint(
                $db,
                $spaceId,
                $captured['assignment_revision_id'],
                $batch->effectiveAt,
                $batch->policyEpoch ?? $captured['start_epoch'],
            );
            if ($endRevisionFingerprint !== $captured['revision_fingerprint']) {
                return "Assignment revision [{$captured['assignment_revision_id']}] boundary changed or expired during export.";
            }
        }
        if ($captured['meter_fingerprint'] !== null) {
            $endFingerprint = self::meterSourceFingerprint(
                $db,
                $spaceId,
                $subject->beneficiary->key(),
                $batch->effectiveAt,
                $captured['storage_meter_id'],
                $captured['storage_pool_id'],
                $captured['grants_pool_id'],
            );
            if ($endFingerprint !== $captured['meter_fingerprint']) {
                return "Metering source version changed during export at policy_epoch [{$captured['start_epoch']}].";
            }
        }

        return null;
    }

    private function detectEpochDrift(string $spaceId, int $expectedEpoch, bool $historical): ?string
    {
        if ($this->catalog === null || $historical) {
            return null;
        }
        $db = $this->catalog->connection();
        if (! self::isRealPostgres($db)) {
            return null;
        }
        $current = self::currentSpaceEpoch($db, $spaceId);
        if ($current === null || $current !== $expectedEpoch) {
            $currentLabel = $current === null ? 'missing' : (string) $current;

            return "Snapshot boundary changed before issuance: expected policy_epoch [$expectedEpoch], current [$currentLabel].";
        }

        return null;
    }

    /**
     * @template T
     *
     * @param  callable(?PostgresConnection): T  $read
     * @return T
     */
    private function withConsistentCatalogRead(callable $read): mixed
    {
        if ($this->catalog === null) {
            return $read(null);
        }
        $db = $this->catalog->connection();
        if (self::isRealPostgres($db) && $db->transactionLevel() === 0) {
            return PolicyView::snapshot($this->catalog, $read);
        }

        return $read($db);
    }

    private static function isRealPostgres(PostgresConnection $db): bool
    {
        try {
            return $db->getPdo()->getAttribute(\PDO::ATTR_DRIVER_NAME) === 'pgsql';
        } catch (Throwable) {
            return false;
        }
    }

    private static function currentSpaceEpoch(PostgresConnection $db, string $spaceId): ?int
    {
        /** @var (stdClass&object{policy_epoch: int|string})|null $row */
        $row = $db->table('trf_spaces')
            ->useWritePdo()
            ->where('id', Ref::normalizeId($spaceId))
            ->first(['policy_epoch']);

        return $row === null ? null : (int) $row->policy_epoch;
    }

    private static function revisionSourceFingerprint(
        PostgresConnection $db,
        string $spaceId,
        string $revisionId,
        DateTimeImmutable $effectiveAt,
        int $policyEpoch,
    ): ?string {
        $normalizedRev = Ref::normalizeId($revisionId);
        if (preg_match(self::UUID_PATTERN, $normalizedRev) !== 1) {
            return null;
        }
        $effectiveTs = CatalogStore::timestamp($effectiveAt);
        /** @var object{id: string, plan_version_id: string, funding_mode: string, valid_range: string, known_range: string, closed_by_revision: int|string|null, valid_now: bool, known_now: bool}|null $row */
        $row = $db->table('trf_assignment_revisions')
            ->useWritePdo()
            ->where('space_id', Ref::normalizeId($spaceId))
            ->where('id', $normalizedRev)
            ->selectRaw(
                'id, plan_version_id, funding_mode, valid::text AS valid_range, known::text AS known_range, closed_by_revision, (valid @> ?::timestamptz) AS valid_now, (known @> ?::bigint) AS known_now',
                [$effectiveTs, $policyEpoch],
            )
            ->first();
        if ($row === null) {
            return 'missing';
        }

        return hash('sha256', CanonicalJson::encode([
            $row->id,
            $row->plan_version_id,
            $row->funding_mode,
            $row->valid_range,
            $row->known_range,
            $row->closed_by_revision === null ? null : (int) $row->closed_by_revision,
            (bool) $row->valid_now,
            (bool) $row->known_now,
        ]));
    }

    /**
     * Pure pre-issuance gate separating wire profile, slot-term, and revision-term checks
     * from both DecideAccess evaluation and Ed25519 signing.
     *
     * @param  list<string>  $activeSlots
     * @param  array<string, mixed>  $metadata
     * @param  list<object>|null  $activeRevisions
     */
    private static function validateCommercialIssuance(
        string $assignmentRevisionId,
        string $fundingMode,
        DateTimeImmutable $issuedAt,
        DateTimeImmutable $termAt,
        ?string $normalizedPaidThrough,
        ?stdClass $normalizedSlotPaidThrough,
        array $activeSlots,
        array $metadata,
        ?array $activeRevisions,
        bool $verifyRevisionFundingMode = true,
    ): void {
        self::assertIssuanceProfileMetadata($metadata);
        self::assertSlotTermsNotExpired($normalizedPaidThrough, $normalizedSlotPaidThrough, $issuedAt, $activeSlots);

        if ($activeRevisions !== null) {
            $activeById = self::indexActiveRevisions($activeRevisions);
            if (! array_key_exists($assignmentRevisionId, $activeById)) {
                throw new InvalidArgumentException("Supplied assignment_revision_id [$assignmentRevisionId] is not active in bitemporal trf_assignment_revisions.");
            }
            if ($verifyRevisionFundingMode) {
                $derivedFromActive = self::deriveFundingModeFromRevisions($activeById);
                if ($derivedFromActive === null || $fundingMode !== $derivedFromActive) {
                    throw new InvalidArgumentException("Supplied funding_mode [$fundingMode] does not match active bitemporal revision funding_mode.");
                }
            }
            self::assertRevisionTermValid($activeById[$assignmentRevisionId], $termAt, $assignmentRevisionId);
        }
    }

    /** @param array<string, mixed> $metadata */
    private static function assertIssuanceProfileMetadata(array $metadata): void
    {
        foreach (['snapshot_profile', 'wire_profile'] as $profileKey) {
            if (! array_key_exists($profileKey, $metadata)) {
                continue;
            }
            $requested = $metadata[$profileKey];
            if (! is_string($requested)) {
                throw new InvalidArgumentException("Snapshot [$profileKey] must be a string profile identifier.");
            }
            $profile = SnapshotProfile::tryFrom($requested);
            if ($profile === null) {
                throw new InvalidArgumentException("Unknown snapshot [$profileKey] value [$requested].");
            }
            self::assertProfileCompatible($profile);
        }

        foreach (['edition', 'scope_key'] as $stringField) {
            if (! array_key_exists($stringField, $metadata)) {
                continue;
            }
            $value = $metadata[$stringField];
            if (! is_string($value) || trim($value) === '') {
                throw new InvalidArgumentException("Snapshot metadata [$stringField] must be a non-empty string.");
            }
        }

        if (array_key_exists('scope_attrs', $metadata)) {
            $attrs = $metadata['scope_attrs'];
            if (! is_array($attrs) && ! $attrs instanceof stdClass) {
                throw new InvalidArgumentException('Snapshot metadata [scope_attrs] must be an object mapping strings to strings.');
            }
            $entries = $attrs instanceof stdClass ? get_object_vars($attrs) : $attrs;
            foreach ($entries as $attrKey => $attrValue) {
                if (! is_string($attrKey) || $attrKey === '' || ! is_string($attrValue)) {
                    throw new InvalidArgumentException("Snapshot metadata [scope_attrs.$attrKey] must map non-empty string keys to string values.");
                }
            }
        }
    }

    /** @param list<string> $activeSlots */
    private static function assertSlotTermsNotExpired(
        ?string $paidThroughPeriod,
        ?stdClass $slotPaidThrough,
        DateTimeImmutable $issuedAt,
        array $activeSlots,
    ): void {
        $issuedPeriod = $issuedAt->setTimezone(new DateTimeZone('UTC'))->format('Y-m');
        if ($paidThroughPeriod !== null && $paidThroughPeriod < $issuedPeriod) {
            throw new InvalidArgumentException(
                "Commercial snapshot paid_through_period [$paidThroughPeriod] expired before issuance period [$issuedPeriod].",
            );
        }
        if ($slotPaidThrough !== null) {
            $activeLookup = array_fill_keys($activeSlots, true);
            foreach (get_object_vars($slotPaidThrough) as $slotKey => $period) {
                if (isset($activeLookup[$slotKey]) && is_string($period) && $period < $issuedPeriod) {
                    throw new InvalidArgumentException(
                        "Slot [$slotKey] paid_through period [$period] expired before issuance period [$issuedPeriod].",
                    );
                }
            }
        }
    }

    private static function assertRevisionTermValid(
        object $revision,
        DateTimeImmutable $at,
        string $revisionId,
    ): void {
        if (property_exists($revision, 'valid') && is_string($revision->valid) && trim($revision->valid) !== '') {
            $range = trim($revision->valid);
            if (strtolower($range) === 'empty') {
                throw new InvalidArgumentException("Assignment revision [$revisionId] has an empty validity range.");
            }
            if (preg_match('/\A([\[(])([^,]*),([^\]\)]*)([\])])\z/', $range, $m) === 1) {
                $lowerInc = $m[1] === '[';
                $lowerRaw = trim($m[2], " \t\"");
                $upperInc = $m[4] === ']';
                $upperRaw = trim($m[3], " \t\"");
                if ($lowerRaw !== '' && $lowerRaw !== '-infinity') {
                    $lower = new DateTimeImmutable($lowerRaw);
                    if ($at < $lower || (! $lowerInc && $at == $lower)) {
                        throw new InvalidArgumentException("Assignment revision [$revisionId] is not yet valid at issuance boundary.");
                    }
                }
                if ($upperRaw !== '' && $upperRaw !== 'infinity') {
                    $upper = new DateTimeImmutable($upperRaw);
                    if ($at > $upper || (! $upperInc && $at == $upper)) {
                        throw new InvalidArgumentException("Assignment revision [$revisionId] term expired before issuance boundary.");
                    }
                }
            } else {
                throw new InvalidArgumentException("Assignment revision [$revisionId] has an unrecognized validity range [$range].");
            }
        }

        if (property_exists($revision, 'valid_from') && $revision->valid_from !== null) {
            $from = $revision->valid_from instanceof \DateTimeInterface
                ? DateTimeImmutable::createFromInterface($revision->valid_from)
                : (is_string($revision->valid_from) ? new DateTimeImmutable($revision->valid_from) : null);
            if ($from !== null && $at < $from) {
                throw new InvalidArgumentException("Assignment revision [$revisionId] is not yet valid at issuance boundary.");
            }
        }

        if (property_exists($revision, 'valid_to') && $revision->valid_to !== null) {
            $to = $revision->valid_to instanceof \DateTimeInterface
                ? DateTimeImmutable::createFromInterface($revision->valid_to)
                : (is_string($revision->valid_to) ? new DateTimeImmutable($revision->valid_to) : null);
            if ($to !== null && $at >= $to) {
                throw new InvalidArgumentException("Assignment revision [$revisionId] term expired before issuance boundary.");
            }
        }
    }

    private static function meterSourceFingerprint(
        PostgresConnection $db,
        string $spaceId,
        string $beneficiaryKey,
        DateTimeImmutable $effectiveAt,
        ?string $storageMeterId,
        ?string $storagePoolId,
        ?string $grantsPoolId,
    ): string {
        $effectiveTs = CatalogStore::timestamp($effectiveAt);
        $parts = [];

        if ($storagePoolId !== null) {
            /** @var object{granted?: ?string, held?: ?string, used?: ?string, expired?: ?string, frozen?: ?string}|null $bal */
            $bal = $db->table('trf_pool_balances')
                ->useWritePdo()
                ->where('space_id', $spaceId)
                ->where('pool_id', $storagePoolId)
                ->first(['granted', 'held', 'used', 'expired', 'frozen']);
            $parts['storage_pool'] = $bal === null ? null : [
                $bal->granted ?? null,
                $bal->held ?? null,
                $bal->used ?? null,
                $bal->expired ?? null,
                $bal->frozen ?? null,
            ];
        }

        if ($storageMeterId !== null) {
            /** @var object{cnt?: int|string, max_obs?: int|string|null, max_rev?: int|string|null, max_src?: int|string|null}|null $gauge */
            $gauge = $db->table('trf_gauge_samples')
                ->useWritePdo()
                ->where('space_id', $spaceId)
                ->where('meter_id', $storageMeterId)
                ->where('series_ref', $beneficiaryKey)
                ->where('event_at', '<=', $effectiveTs)
                ->selectRaw('COUNT(*) AS cnt, MAX(observation_seq) AS max_obs, MAX(revision) AS max_rev, MAX(source_seq) AS max_src')
                ->first();
            $parts['gauge'] = $gauge === null ? null : [
                (string) ($gauge->cnt ?? '0'),
                isset($gauge->max_obs) ? (string) $gauge->max_obs : null,
                isset($gauge->max_rev) ? (string) $gauge->max_rev : null,
                isset($gauge->max_src) ? (string) $gauge->max_src : null,
            ];
        }

        if ($grantsPoolId !== null) {
            /** @var object{cnt?: int|string, sum_granted?: ?string, sum_used?: ?string, sum_frozen?: ?string, max_voided?: ?string}|null $grants */
            $grants = $db->table('trf_grants')
                ->useWritePdo()
                ->where('space_id', $spaceId)
                ->where('pool_id', $grantsPoolId)
                ->selectRaw('COUNT(*) AS cnt, COALESCE(SUM(granted), 0)::text AS sum_granted, COALESCE(SUM(used), 0)::text AS sum_used, COALESCE(SUM(frozen), 0)::text AS sum_frozen, MAX(voided_at)::text AS max_voided')
                ->first();
            /** @var object{cnt?: int|string}|null $movements */
            $movements = $db->table('trf_movements')
                ->useWritePdo()
                ->where('space_id', $spaceId)
                ->where('pool_id', $grantsPoolId)
                ->where('effective_at', '<=', $effectiveTs)
                ->selectRaw('COUNT(*) AS cnt')
                ->first();
            $parts['grants'] = $grants === null ? null : [
                (string) ($grants->cnt ?? '0'),
                $grants->sum_granted ?? '0',
                $grants->sum_used ?? '0',
                $grants->sum_frozen ?? '0',
                $grants->max_voided ?? null,
                (string) ($movements->cnt ?? '0'),
            ];
        }

        return hash('sha256', CanonicalJson::encode($parts));
    }

    /**
     * Validate optional cross-store boundary metadata (policy_epoch / epoch / control_position / snapshot_position)
     * across separate metering source readings without mutating signed payloads.
     *
     * @param  array<string, mixed>|null  $storageGauge
     * @param  array<string, mixed>|null  $seatOccupancy
     * @param  list<array<string, mixed>>|null  $finiteGrants
     */
    private static function assertSeparateStoreConsistency(
        int $policyEpoch,
        ?array $storageGauge,
        ?array $seatOccupancy,
        ?array $finiteGrants,
    ): void {
        $sources = [
            'storage_gauge' => $storageGauge,
            'seat_occupancy' => $seatOccupancy,
        ];
        /** @var array<string, string|null> $positions */
        $positions = [];
        $hasAnyPosition = false;

        foreach ($sources as $name => $reading) {
            if ($reading === null) {
                continue;
            }
            foreach (['policy_epoch', 'epoch'] as $epochKey) {
                if (array_key_exists($epochKey, $reading)) {
                    $srcEpoch = $reading[$epochKey];
                    if (! is_int($srcEpoch) || $srcEpoch !== $policyEpoch) {
                        $shown = is_scalar($srcEpoch) ? (string) $srcEpoch : get_debug_type($srcEpoch);
                        throw new RuntimeException("Cross-store boundary mismatch: [$name.$epochKey] is [$shown], expected [$policyEpoch].");
                    }
                }
            }
            $pos = self::extractControlPosition($reading);
            if ($pos !== null) {
                $hasAnyPosition = true;
            }
            $positions[$name] = $pos;
        }

        if ($finiteGrants !== null && $finiteGrants !== []) {
            $grantPos = null;
            foreach ($finiteGrants as $index => $grant) {
                foreach (['policy_epoch', 'epoch'] as $epochKey) {
                    if (array_key_exists($epochKey, $grant)) {
                        $srcEpoch = $grant[$epochKey];
                        if (! is_int($srcEpoch) || $srcEpoch !== $policyEpoch) {
                            $shown = is_scalar($srcEpoch) ? (string) $srcEpoch : get_debug_type($srcEpoch);
                            throw new RuntimeException("Cross-store boundary mismatch: [finite_grants.$index.$epochKey] is [$shown], expected [$policyEpoch].");
                        }
                    }
                }
                $entryPos = self::extractControlPosition($grant);
                if ($entryPos !== null) {
                    $hasAnyPosition = true;
                    if ($grantPos !== null && $grantPos !== $entryPos) {
                        throw new RuntimeException("Cross-store consistency is unproven: conflicting control positions [$grantPos] and [$entryPos] inside [finite_grants].");
                    }
                    $grantPos = $entryPos;
                }
            }
            $positions['finite_grants'] = $grantPos;
        }

        if (! $hasAnyPosition) {
            return;
        }

        $expectedPos = null;
        foreach ($positions as $name => $pos) {
            if ($pos === null) {
                throw new RuntimeException("Cross-store consistency is unproven: source [$name] is missing a shared control_position/snapshot_position.");
            }
            if ($expectedPos === null) {
                $expectedPos = $pos;
            } elseif ($pos !== $expectedPos) {
                throw new RuntimeException("Cross-store consistency is unproven: source [$name] control position [$pos] does not match [$expectedPos].");
            }
        }
    }

    /** @param  array<string, mixed>  $reading */
    private static function extractControlPosition(array $reading): ?string
    {
        foreach (['control_position', 'snapshot_position'] as $key) {
            if (! array_key_exists($key, $reading) || $reading[$key] === null) {
                continue;
            }
            $value = $reading[$key];
            if (is_int($value) || is_string($value)) {
                $normalized = trim((string) $value);
                if ($normalized !== '') {
                    return $normalized;
                }
            }
            throw new RuntimeException("Invalid cross-store [$key] value: expected non-empty string or integer.");
        }

        return null;
    }

    /** @param  array<string, mixed>  $context */
    private static function isHistoricalContext(array $context): bool
    {
        foreach (['known_at', 'knownAt', 'known_epoch', 'knownEpoch'] as $key) {
            if (array_key_exists($key, $context) && $context[$key] !== null) {
                return true;
            }
        }

        return false;
    }

    /**
     * Resolve an unambiguous pool balance from CatalogStore following ConfigureFunding::bindingAt()
     * selection semantics (assignment_id, included_basis_ref, coverage_selector + ancestors, scope_ref,
     * bitemporal valid/known). Fails closed on ambiguous pools or missing bindings when binding
     * criteria are present — never selects an arbitrary pool by pool_key or unfiltered binding_key.
     *
     * @param  'storage_gauge'|'finite_grants'  $poolFilterKind
     * @param  list<object>|null  $activeRevisions
     * @param  list<string>  $activeSlots
     * @return object{pool_id?: string, meter_id?: string, granted?: ?string, used?: ?string}|null
     */
    private function resolveAuthoritativePoolFromCatalog(
        PostgresConnection $db,
        string $spaceId,
        SubjectRef $subject,
        DecisionBatch $batch,
        string $poolFilterKind,
        ?string $assignmentRevisionId = null,
        ?array $activeRevisions = null,
        array $activeSlots = [],
    ): ?object {
        $bindingTargets = self::collectPoolBindingTargets(
            $subject,
            $batch,
            $assignmentRevisionId,
            $activeRevisions,
            $activeSlots,
        );

        if ($bindingTargets !== []) {
            $matchedPools = [];
            foreach ($bindingTargets as $target) {
                $base = $db->table('trf_pool_balances as b')
                    ->join('trf_pool_bindings as pb', static function (JoinClause $join): void {
                        $join->on('pb.space_id', '=', 'b.space_id')
                            ->on('pb.pool_id', '=', 'b.pool_id')
                            ->on('pb.meter_id', '=', 'b.meter_id');
                    })
                    ->join('trf_pools as p', static function (JoinClause $join): void {
                        $join->on('p.space_id', '=', 'b.space_id')
                            ->on('p.id', '=', 'b.pool_id');
                    })
                    ->join('trf_meters as m', static function (JoinClause $join): void {
                        $join->on('m.space_id', '=', 'b.space_id')
                            ->on('m.id', '=', 'b.meter_id');
                    })
                    ->where('b.space_id', $spaceId)
                    ->where('pb.assignment_id', $target['assignment_id'])
                    ->where('pb.included_basis_ref', $target['included_basis_ref'])
                    ->where('pb.scope_ref', $target['scope_ref'])
                    ->whereNotNull('b.granted');

                self::applyPoolKindFilter($base, $poolFilterKind);

                if ($batch->policyEpoch !== null) {
                    if ($db->getTablePrefix() === '') {
                        $base->whereRaw(
                            'pb.valid @> ?::timestamptz AND pb.known @> ?::bigint',
                            [CatalogStore::timestamp($batch->effectiveAt), $batch->policyEpoch],
                        );
                    } else {
                        $base->whereIn('pb.id', static function (Builder $sub) use ($spaceId, $batch): void {
                            $sub->from('trf_pool_bindings')
                                ->select('id')
                                ->where('space_id', $spaceId)
                                ->whereRaw(
                                    'valid @> ?::timestamptz AND known @> ?::bigint',
                                    [CatalogStore::timestamp($batch->effectiveAt), $batch->policyEpoch],
                                );
                        });
                    }
                }

                foreach ($target['selectors'] as $selector) {
                    /** @var list<object{pool_id?: string, meter_id?: string, granted?: ?string, used?: ?string}> $rows */
                    $rows = (clone $base)
                        ->where('pb.coverage_selector', $selector)
                        ->limit(2)
                        ->get(['b.pool_id', 'b.meter_id', 'b.granted', 'b.used'])
                        ->all();
                    if ($rows !== []) {
                        if (count($rows) > 1) {
                            throw new InvalidArgumentException("Ambiguous [$poolFilterKind] pool bindings matched coverage_selector [$selector] in CatalogStore.");
                        }
                        $row = $rows[0];
                        $poolIdentity = ((string) ($row->pool_id ?? '')).'|'.((string) ($row->meter_id ?? ''));
                        $matchedPools[$poolIdentity] = $row;
                        break;
                    }
                }
            }

            if (count($matchedPools) > 1) {
                throw new InvalidArgumentException("Ambiguous [$poolFilterKind] pools resolved across bindings in CatalogStore; cannot choose pool deterministically.");
            }

            if (count($matchedPools) === 1) {
                return array_values($matchedPools)[0];
            }

            // Binding criteria were present, yet no matching binding existed: fail closed
            // rather than pulling an unrelated pool belonging to the same owner.
            return null;
        }

        // No binding criteria available: accept owner pool ONLY when strictly unique (never pick first by pool_key).
        $beneficiaryKey = $subject->beneficiary->key();
        $ownerQuery = $db->table('trf_pool_balances as b')
            ->join('trf_pools as p', static function (JoinClause $join): void {
                $join->on('p.space_id', '=', 'b.space_id')
                    ->on('p.id', '=', 'b.pool_id');
            })
            ->join('trf_meters as m', static function (JoinClause $join): void {
                $join->on('m.space_id', '=', 'b.space_id')
                    ->on('m.id', '=', 'b.meter_id');
            })
            ->where('b.space_id', $spaceId)
            ->where('p.owner_ref', $beneficiaryKey)
            ->whereNotNull('b.granted');

        self::applyPoolKindFilter($ownerQuery, $poolFilterKind);

        /** @var list<object{pool_id?: string, meter_id?: string, granted?: ?string, used?: ?string}> $ownerPools */
        $ownerPools = $ownerQuery
            ->limit(2)
            ->get(['b.pool_id', 'b.meter_id', 'b.granted', 'b.used'])
            ->all();

        if (count($ownerPools) > 1) {
            throw new InvalidArgumentException(
                "Ambiguous [$poolFilterKind] pools found for owner in CatalogStore; supply explicit pool bindings or a dedicated reader.",
            );
        }

        return $ownerPools[0] ?? null;
    }

    /**
     * Restrict pool selection strictly to the intended meter purpose:
     * - `storage_gauge`: meters with `aggregation = 'storage_gauge'`.
     * - `finite_grants`: `finite_grants` pools backed by an additive AI credits meter
     *   (`AI_CREDITS_METER_KEYS`) so unrelated finite-grant pools can never be signed as AI credits.
     *
     * @param  'storage_gauge'|'finite_grants'  $poolFilterKind
     */
    private static function applyPoolKindFilter(Builder $query, string $poolFilterKind): void
    {
        if ($poolFilterKind === 'storage_gauge') {
            $query->where('m.aggregation', 'storage_gauge');

            return;
        }

        $query->where('p.mode', 'finite_grants')
            ->where('m.aggregation', 'additive')
            ->whereIn('m.meter_key', self::AI_CREDITS_METER_KEYS);
    }

    /**
     * Collect binding targets matching ConfigureFunding::bindingAt() criteria from DecisionBatch
     * decisions or active bitemporal assignment revisions.
     *
     * @param  list<object>|null  $activeRevisions
     * @param  list<string>  $activeSlots
     * @return list<array{assignment_id: string, included_basis_ref: string, selectors: list<string>, scope_ref: string}>
     */
    private static function collectPoolBindingTargets(
        SubjectRef $subject,
        DecisionBatch $batch,
        ?string $assignmentRevisionId,
        ?array $activeRevisions,
        array $activeSlots,
    ): array {
        $targets = [];
        foreach ($batch->decisions as $decision) {
            if ($decision->outcome !== DecisionOutcome::Allow) {
                continue;
            }
            if ($decision->assignmentId === null || $decision->includedFunding === null
                || $decision->coverageSelector === null || $decision->scopeRef === null) {
                continue;
            }
            $selectors = self::expandCoverageSelectors([$decision->coverageSelector]);
            if ($selectors === []) {
                continue;
            }
            $targets[] = [
                'assignment_id' => Ref::normalizeId($decision->assignmentId),
                'included_basis_ref' => $decision->includedFunding->key(),
                'selectors' => $selectors,
                'scope_ref' => $decision->scopeRef->key(),
            ];
        }

        if ($targets !== [] || $activeRevisions === null) {
            return $targets;
        }

        $normalizedRevId = $assignmentRevisionId !== null && trim($assignmentRevisionId) !== ''
            ? Ref::normalizeId(trim($assignmentRevisionId))
            : null;

        foreach ($activeRevisions as $row) {
            if ($normalizedRevId !== null) {
                if (! property_exists($row, 'id') || ! is_string($row->id) || trim($row->id) === ''
                    || Ref::normalizeId(trim($row->id)) !== $normalizedRevId) {
                    continue;
                }
            }
            if (! property_exists($row, 'assignment_id') || ! is_string($row->assignment_id) || trim($row->assignment_id) === ''
                || ! property_exists($row, 'included_basis_ref') || ! is_string($row->included_basis_ref) || trim($row->included_basis_ref) === '') {
                continue;
            }
            $rawSelectors = [];
            if (property_exists($row, 'slot') && is_string($row->slot) && trim($row->slot) !== '') {
                $rawSelectors[] = trim($row->slot);
            }
            foreach ($activeSlots as $slot) {
                if (! in_array($slot, $rawSelectors, true)) {
                    $rawSelectors[] = $slot;
                }
            }
            $selectors = self::expandCoverageSelectors($rawSelectors);
            if ($selectors === []) {
                continue;
            }
            $targets[] = [
                'assignment_id' => Ref::normalizeId(trim($row->assignment_id)),
                'included_basis_ref' => trim($row->included_basis_ref),
                'selectors' => $selectors,
                'scope_ref' => $subject->beneficiary->key(),
            ];
        }

        return $targets;
    }

    /**
     * Expand coverage selectors in most-specific-first order, appending ltree ancestors
     * for valid CoveragePath values identically to ConfigureFunding::bindingAt().
     *
     * @param  list<string>  $rawSelectors
     * @return list<string>
     */
    private static function expandCoverageSelectors(array $rawSelectors): array
    {
        $selectors = [];
        foreach ($rawSelectors as $raw) {
            $trimmed = trim($raw);
            if ($trimmed === '') {
                continue;
            }
            $normalized = Ref::normalizeId($trimmed);
            if (! in_array($normalized, $selectors, true)) {
                $selectors[] = $normalized;
            }
            if (preg_match('/\A[a-zA-Z0-9_]+(?:\.[a-zA-Z0-9_]+)*\z/', $normalized) === 1) {
                foreach (array_reverse(CoveragePath::ancestors($normalized)) as $ancestor) {
                    if (! in_array($ancestor, $selectors, true)) {
                        $selectors[] = $ancestor;
                    }
                }
            }
        }

        return $selectors;
    }

    /**
     * Fail-closed verification of a SignedSnapshot or raw JCS JSON + signature against an Ed25519 public key.
     */
    public static function verify(
        SignedSnapshot|string $snapshotOrCanonicalJson,
        string $publicKey,
        ?string $signatureBase64 = null,
        ?string $expectedMerkleRoot = null,
    ): bool {
        self::assertSodium();
        if (strlen($publicKey) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES) {
            return false;
        }

        $snapshot = $snapshotOrCanonicalJson instanceof SignedSnapshot ? $snapshotOrCanonicalJson : null;
        if ($snapshot !== null) {
            if ($snapshot->schema !== self::ENVELOPE_SCHEMA
                || $snapshot->algorithm !== self::ALGORITHM
                || $snapshot->canonicalization !== self::CANONICALIZATION
                || $snapshot->keyId === '') {
                return false;
            }
            $canonicalJson = $snapshot->canonicalJson;
            $signatureBase64 ??= $snapshot->signature;
            $expectedMerkleRoot ??= $snapshot->merkleRoot;
        } else {
            $canonicalJson = $snapshotOrCanonicalJson;
        }

        if ($signatureBase64 === null || $signatureBase64 === '') {
            return false;
        }

        $rawSignature = base64_decode($signatureBase64, true);
        if ($rawSignature === false || strlen($rawSignature) !== SODIUM_CRYPTO_SIGN_BYTES) {
            return false;
        }

        try {
            $decodedObj = json_decode($canonicalJson, flags: JSON_THROW_ON_ERROR);
            if (! $decodedObj instanceof stdClass) {
                return false;
            }
            if (! hash_equals(CanonicalJson::encode($decodedObj), $canonicalJson)) {
                return false;
            }
            self::assertNoForbiddenEnvelopeKeys($decodedObj);

            if (($decodedObj->schema ?? null) !== self::ENVELOPE_SCHEMA
                || ! is_string($decodedObj->space_id ?? null)
                || ! ($decodedObj->subject ?? null) instanceof stdClass
                || ! is_int($decodedObj->policy_epoch ?? null)
                || $decodedObj->policy_epoch < 0
                || ! is_string($decodedObj->issued_at ?? null)
                || ! is_string($decodedObj->expires_at ?? null)
                || ! ($decodedObj->features ?? null) instanceof stdClass
                || ! ($decodedObj->quotas ?? null) instanceof stdClass
                || ! is_string($decodedObj->policy_content_sha256 ?? null)) {
                return false;
            }

            $spaceId = $decodedObj->space_id;
            $subjectObj = $decodedObj->subject;
            $policyEpoch = $decodedObj->policy_epoch;
            $featuresRaw = $decodedObj->features;
            $quotasRaw = $decodedObj->quotas;
            $policyContentSha = $decodedObj->policy_content_sha256;

            $subjectVars = get_object_vars($subjectObj);
            if (count($subjectVars) !== 3
                || ! is_string($subjectVars['namespace'] ?? null)
                || ! is_string($subjectVars['type'] ?? null)
                || ! is_string($subjectVars['external_id'] ?? null)) {
                return false;
            }

            $commercialExtras = self::extractAndValidateCommercialFields($decodedObj);
            $featuresObj = self::normalizeFeatures($featuresRaw);
            if ($commercialExtras !== []) {
                self::assertNoFloats($decodedObj, 'payload');
                $quotasObj = self::normalizeCommercialQuotas($quotasRaw, allowDerive: false, requireStorageGauge: true);
            } else {
                $quotasObj = self::normalizeQuotas($quotasRaw);
            }

            $expectedContent = self::contentDigest(
                $spaceId,
                $subjectObj,
                $policyEpoch,
                $featuresObj,
                $quotasObj,
                $commercialExtras,
            );
            if (! hash_equals($expectedContent, $policyContentSha)) {
                return false;
            }

            [$computedRoot, $computedProofs] = self::buildMerkleTree($decodedObj);
            if ($expectedMerkleRoot !== null && ! hash_equals($computedRoot, $expectedMerkleRoot)) {
                return false;
            }

            if ($snapshot !== null) {
                if (! hash_equals($policyContentSha, $snapshot->policyContentSha256)
                    || ! hash_equals($computedRoot, $snapshot->merkleRoot)
                    || ! self::sameMerkleProofs($computedProofs, $snapshot->merkleProofs)) {
                    return false;
                }
                if (! hash_equals($canonicalJson, CanonicalJson::encode((object) $snapshot->payload))) {
                    return false;
                }
            }

            return sodium_crypto_sign_verify_detached($rawSignature, $canonicalJson, $publicKey);
        } catch (Throwable) {
            return false;
        }
    }

    private static function publicValue(mixed $value): mixed
    {
        if ($value instanceof stdClass) {
            $fields = array_map(self::publicValue(...), get_object_vars($value));

            // Keep array access for maps that still encode as objects.
            return array_is_list($fields) ? (object) $fields : $fields;
        }

        return is_array($value) ? array_map(self::publicValue(...), $value) : $value;
    }

    /**
     * Verify a single leaf inclusion proof against a verified Merkle root.
     *
     * @param  array{leaf_hash: string, index: int, siblings: list<array{position: 'left'|'right', hash: string}>}  $proof
     */
    public static function verifyMerkleProof(string $merkleRoot, string $leafKey, mixed $leafValue, array $proof): bool
    {
        try {
            $leafHash = self::leafHash($leafKey, $leafValue);
            if (! hash_equals(bin2hex($leafHash), $proof['leaf_hash'])) {
                return false;
            }
            $current = $leafHash;
            foreach ($proof['siblings'] as $sibling) {
                $siblingBin = hex2bin($sibling['hash']);
                if ($siblingBin === false || strlen($siblingBin) !== 32) {
                    return false;
                }
                $current = $sibling['position'] === 'left'
                    ? self::nodeHash($siblingBin, $current)
                    : self::nodeHash($current, $siblingBin);
            }

            return hash_equals($merkleRoot, bin2hex($current));
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * @param  array<array-key, mixed>|stdClass  $features
     */
    private static function normalizeFeatures(array|stdClass $features): stdClass
    {
        $entries = $features instanceof stdClass ? get_object_vars($features) : $features;
        $normalized = [];
        foreach ($entries as $key => $entry) {
            $keyStr = (string) $key;
            if ($keyStr === '') {
                throw new InvalidArgumentException('Snapshot feature keys must be non-empty strings.');
            }
            if ($entry instanceof stdClass) {
                $vars = get_object_vars($entry);
            } elseif (is_array($entry)) {
                $vars = $entry;
            } else {
                throw new InvalidArgumentException('Snapshot feature entries must be objects.');
            }
            $state = $vars['rule_state'] ?? null;
            $limit = $vars['limit_minor'] ?? null;
            if ($state === RuleState::Unlimited->value) {
                if ($limit !== null) {
                    throw new InvalidArgumentException('RuleState::Unlimited requires limit_minor === null.');
                }
            }
            if ($limit !== null) {
                if (! is_string($limit)) {
                    throw new InvalidArgumentException('Snapshot feature limit_minor must be a decimal string or null.');
                }
                self::assertLimit($limit);
            }
            $normalized[$keyStr] = $entry;
        }
        ksort($normalized, SORT_STRING);

        return (object) $normalized;
    }

    /**
     * @param  array<array-key, mixed>|stdClass  $quotas
     */
    private static function normalizeQuotas(array|stdClass $quotas): stdClass
    {
        $entries = $quotas instanceof stdClass ? get_object_vars($quotas) : $quotas;
        $normalized = [];
        foreach ($entries as $key => $entry) {
            $keyStr = (string) $key;
            if ($keyStr === '') {
                throw new InvalidArgumentException('Snapshot quota keys must be non-empty strings.');
            }
            if ($entry instanceof stdClass) {
                $vars = get_object_vars($entry);
            } elseif (is_array($entry)) {
                $vars = $entry;
            } else {
                throw new InvalidArgumentException('Snapshot quota entries must be objects.');
            }
            foreach (['limit_minor', 'used_minor', 'remaining_minor'] as $field) {
                if (! array_key_exists($field, $vars) || $vars[$field] === null) {
                    continue;
                }
                if (! is_string($vars[$field])) {
                    throw new InvalidArgumentException("Snapshot quota [$field] must be a canonical decimal string or null.");
                }
                self::assertLimit($vars[$field]);
            }
            $normalized[$keyStr] = $entry;
        }
        ksort($normalized, SORT_STRING);

        return (object) $normalized;
    }

    private static function assertLimit(?string $limit): void
    {
        if ($limit === null) {
            return;
        }
        if (preg_match('/\A(?:0|[1-9][0-9]{0,37})\z/', $limit) !== 1) {
            throw new InvalidArgumentException('Snapshot limits must be null (unlimited) or canonical non-negative numeric(38,0) strings.');
        }
    }

    /**
     * @param  array<string, mixed>  $commercialExtras
     */
    private static function contentDigest(
        string $spaceId,
        stdClass $subject,
        int $policyEpoch,
        stdClass $features,
        stdClass $quotas,
        array $commercialExtras = [],
    ): string {
        $material = [
            'space_id' => $spaceId,
            'subject' => $subject,
            'policy_epoch' => $policyEpoch,
            'features' => $features,
            'quotas' => $quotas,
        ];
        foreach ($commercialExtras as $key => $value) {
            $material[$key] = $value;
        }

        return hash('sha256', CanonicalJson::encode($material));
    }

    /**
     * @return array{string, array<string, array{leaf_hash: string, index: int, siblings: list<array{position: 'left'|'right', hash: string}>}>}
     */
    private static function buildMerkleTree(stdClass $payload): array
    {
        $leaves = [
            'meta.schema' => $payload->schema ?? null,
            'meta.space_id' => $payload->space_id ?? null,
            'meta.subject' => $payload->subject ?? null,
            'meta.policy_epoch' => $payload->policy_epoch ?? null,
            'meta.issued_at' => $payload->issued_at ?? null,
            'meta.expires_at' => $payload->expires_at ?? null,
            'meta.policy_content_sha256' => $payload->policy_content_sha256 ?? null,
        ];
        foreach (['assignment_revision_id', 'funding_mode', 'active_slots', 'paid_through_period', 'slot_paid_through', 'metadata'] as $commercialKey) {
            if (property_exists($payload, $commercialKey)) {
                $leaves['meta.'.$commercialKey] = $payload->{$commercialKey};
            }
        }
        $features = ($payload->features ?? null) instanceof stdClass ? get_object_vars($payload->features) : [];
        ksort($features, SORT_STRING);
        foreach ($features as $key => $value) {
            $leaves['features.'.(string) $key] = $value;
        }
        $quotas = ($payload->quotas ?? null) instanceof stdClass ? get_object_vars($payload->quotas) : [];
        ksort($quotas, SORT_STRING);
        foreach ($quotas as $key => $value) {
            $leaves['quotas.'.(string) $key] = $value;
        }

        $leafKeys = array_keys($leaves);
        $nodes = [];
        $leafHashes = [];
        foreach ($leaves as $leafKey => $leafValue) {
            $hash = self::leafHash($leafKey, $leafValue);
            $nodes[] = $hash;
            $leafHashes[] = bin2hex($hash);
        }

        /** @var list<list<array{position: 'left'|'right', hash: string}>> $paths */
        $paths = array_fill(0, count($nodes), []);
        /** @var list<list<int>> $groups */
        $groups = array_map(static fn (int $idx): array => [$idx], array_keys($nodes));

        while (count($nodes) > 1) {
            if (count($nodes) % 2 === 1) {
                $nodes[] = $nodes[count($nodes) - 1];
                $groups[] = [];
            }
            $nextNodes = [];
            $nextGroups = [];
            for ($i = 0, $n = count($nodes); $i < $n; $i += 2) {
                $left = $nodes[$i];
                $right = $nodes[$i + 1];
                $leftHex = bin2hex($left);
                $rightHex = bin2hex($right);
                foreach ($groups[$i] as $leafIndex) {
                    $paths[$leafIndex][] = ['position' => 'right', 'hash' => $rightHex];
                }
                foreach ($groups[$i + 1] as $leafIndex) {
                    $paths[$leafIndex][] = ['position' => 'left', 'hash' => $leftHex];
                }
                $nextNodes[] = self::nodeHash($left, $right);
                $nextGroups[] = [...$groups[$i], ...$groups[$i + 1]];
            }
            $nodes = $nextNodes;
            $groups = $nextGroups;
        }

        $proofs = [];
        foreach ($leafKeys as $index => $leafKey) {
            $proofs[$leafKey] = [
                'leaf_hash' => $leafHashes[$index],
                'index' => $index,
                'siblings' => $paths[$index],
            ];
        }

        return [bin2hex($nodes[0]), $proofs];
    }

    private static function leafHash(string $key, mixed $value): string
    {
        return hash('sha256', "\x00".CanonicalJson::encode(['key' => $key, 'value' => $value]), true);
    }

    private static function nodeHash(string $left, string $right): string
    {
        return hash('sha256', "\x01".$left.$right, true);
    }

    /**
     * @param  array<string, array{leaf_hash: string, index: int, siblings: list<array{position: 'left'|'right', hash: string}>}>  $expected
     * @param  array<mixed>  $actual
     */
    private static function sameMerkleProofs(array $expected, array $actual): bool
    {
        if (count($expected) !== count($actual)) {
            return false;
        }
        foreach ($expected as $leafKey => $proof) {
            if (! array_key_exists($leafKey, $actual) || ! self::sameDecodedPayload($proof, $actual[$leafKey])) {
                return false;
            }
        }

        return true;
    }

    private static function sameDecodedPayload(mixed $expected, mixed $actual): bool
    {
        if (! is_array($expected) || ! is_array($actual)) {
            return $expected === $actual;
        }
        if (count($expected) !== count($actual)) {
            return false;
        }
        if ($expected === []) {
            return true;
        }
        if (array_is_list($expected) !== array_is_list($actual)) {
            return false;
        }
        if (array_is_list($expected)) {
            foreach ($expected as $index => $item) {
                if (! self::sameDecodedPayload($item, $actual[$index])) {
                    return false;
                }
            }

            return true;
        }
        foreach ($expected as $key => $value) {
            if (! array_key_exists($key, $actual) || ! self::sameDecodedPayload($value, $actual[$key])) {
                return false;
            }
        }

        return true;
    }

    /**
     * @return array<string, mixed>
     */
    private static function extractAndValidateCommercialFields(stdClass $decodedObj): array
    {
        $hasCommercial = property_exists($decodedObj, 'assignment_revision_id')
            || property_exists($decodedObj, 'funding_mode')
            || property_exists($decodedObj, 'active_slots')
            || property_exists($decodedObj, 'paid_through_period')
            || property_exists($decodedObj, 'slot_paid_through')
            || property_exists($decodedObj, 'metadata');

        if (! $hasCommercial) {
            return [];
        }

        if (! is_string($decodedObj->assignment_revision_id ?? null) || trim($decodedObj->assignment_revision_id) === '') {
            throw new InvalidArgumentException('Plane C snapshot requires a non-empty assignment_revision_id.');
        }
        if (! is_string($decodedObj->funding_mode ?? null)) {
            throw new InvalidArgumentException('Plane C snapshot requires a valid funding_mode.');
        }
        self::assertFundingMode($decodedObj->funding_mode);

        if (! is_array($decodedObj->active_slots ?? null) || ! array_is_list($decodedObj->active_slots)) {
            throw new InvalidArgumentException('Plane C snapshot requires active_slots list.');
        }
        $slotStrings = [];
        foreach ($decodedObj->active_slots as $slot) {
            if (! is_string($slot)) {
                throw new InvalidArgumentException('Plane C snapshot active_slots must contain only strings.');
            }
            $slotStrings[] = $slot;
        }
        $metadata = ($decodedObj->metadata ?? null) instanceof stdClass ? get_object_vars($decodedObj->metadata) : [];
        if (property_exists($decodedObj, 'product_code') !== array_key_exists('product_code', $metadata)
            || ($decodedObj->product_code ?? null) !== ($metadata['product_code'] ?? null)) {
            throw new InvalidArgumentException('Snapshot product_code does not match metadata.');
        }
        $registry = self::registry($metadata);
        $normalizedSlots = $registry->normalize($slotStrings);
        if ($normalizedSlots !== $slotStrings) {
            throw new InvalidArgumentException('Plane C snapshot active_slots must be canonical and sorted.');
        }

        $extras = [
            'assignment_revision_id' => $decodedObj->assignment_revision_id,
            'funding_mode' => $decodedObj->funding_mode,
            'active_slots' => $normalizedSlots,
        ];

        if (property_exists($decodedObj, 'paid_through_period')) {
            if (! is_string($decodedObj->paid_through_period)) {
                throw new InvalidArgumentException('paid_through_period must be a YYYY-MM string.');
            }
            $extras['paid_through_period'] = self::normalizePeriod($decodedObj->paid_through_period, 'paid_through_period');
        }

        if (property_exists($decodedObj, 'slot_paid_through')) {
            if (! $decodedObj->slot_paid_through instanceof stdClass) {
                throw new InvalidArgumentException('slot_paid_through must be a JSON object.');
            }
            $rawMap = [];
            foreach (get_object_vars($decodedObj->slot_paid_through) as $slotKey => $period) {
                if (! is_string($period)) {
                    throw new InvalidArgumentException("slot_paid_through[$slotKey] must be a YYYY-MM string.");
                }
                $rawMap[(string) $slotKey] = $period;
            }
            $normalizedMap = self::normalizeSlotPaidThrough($rawMap, $registry);
            if ($normalizedMap === null) {
                throw new InvalidArgumentException('slot_paid_through cannot be empty when present.');
            }
            $extras['slot_paid_through'] = $normalizedMap;
        }

        if (property_exists($decodedObj, 'metadata')) {
            if (! $decodedObj->metadata instanceof stdClass) {
                throw new InvalidArgumentException('metadata must be a JSON object.');
            }
            $extras['metadata'] = $decodedObj->metadata;
        }

        return $extras;
    }

    /**
     * @param  array<array-key, mixed>|stdClass  $quotas
     * @param  array<string, mixed>|null  $seatOccupancy
     * @param  array<string, mixed>|null  $storageGauge
     * @param  list<array<string, mixed>>|null  $finiteGrants
     */
    private static function normalizeCommercialQuotas(
        array|stdClass $quotas,
        ?array $seatOccupancy = null,
        ?array $storageGauge = null,
        ?array $finiteGrants = null,
        bool $allowDerive = true,
        bool $requireStorageGauge = true,
    ): stdClass {
        $entries = $quotas instanceof stdClass ? get_object_vars($quotas) : $quotas;
        if ($seatOccupancy !== null) {
            if (array_key_exists('seat_occupancy', $entries)
                && CanonicalJson::encode(self::toCanonicalValue($entries['seat_occupancy'])) !== CanonicalJson::encode(self::toCanonicalValue($seatOccupancy))) {
                throw new InvalidArgumentException('Conflicting seat_occupancy supplied in quotas and parameter.');
            }
            $entries['seat_occupancy'] = $seatOccupancy;
        }
        if ($storageGauge !== null) {
            if (array_key_exists('storage_gauge', $entries)
                && CanonicalJson::encode(self::toCanonicalValue($entries['storage_gauge'])) !== CanonicalJson::encode(self::toCanonicalValue($storageGauge))) {
                throw new InvalidArgumentException('Conflicting storage_gauge supplied in quotas and parameter.');
            }
            $entries['storage_gauge'] = $storageGauge;
        }
        if ($finiteGrants !== null) {
            if (array_key_exists('finite_grants', $entries)
                && CanonicalJson::encode(self::toCanonicalValue($entries['finite_grants'])) !== CanonicalJson::encode(self::toCanonicalValue($finiteGrants))) {
                throw new InvalidArgumentException('Conflicting finite_grants supplied in quotas and parameter.');
            }
            $entries['finite_grants'] = $finiteGrants;
        }

        $normalized = [];
        foreach ($entries as $key => $value) {
            $keyStr = (string) $key;
            if ($keyStr === '') {
                throw new InvalidArgumentException('Snapshot quota keys must be non-empty strings.');
            }
            if (in_array($keyStr, self::COMMERCIAL_QUOTA_STRING_FIELDS, true)) {
                if (! is_string($value)) {
                    throw new InvalidArgumentException("Commercial quota [$keyStr] must be a canonical 64-bit decimal string.");
                }
                self::assertInt64String($value, $keyStr);
                $normalized[$keyStr] = $value;

                continue;
            }
            if (in_array($keyStr, self::COMMERCIAL_QUOTA_INT_FIELDS, true)) {
                if ($value === null && $keyStr !== 'occupied_seats') {
                    $normalized[$keyStr] = null;

                    continue;
                }
                $maximum = $keyStr === 'occupied_seats' ? self::MAX_SAFE_JCS_INT : 4_294_967_295;
                if (! is_int($value) || $value < 0 || $value > $maximum) {
                    throw new InvalidArgumentException("Commercial quota [$keyStr] must be a non-negative integer up to $maximum.");
                }
                $normalized[$keyStr] = $value;

                continue;
            }
            if ($keyStr === 'finite_grants') {
                if (! is_array($value) || ! array_is_list($value)) {
                    throw new InvalidArgumentException('Commercial quota [finite_grants] must be a list.');
                }
                $grants = [];
                foreach ($value as $grant) {
                    $grants[] = self::normalizeQuotaSubObject($grant, 'finite_grants');
                }
                $normalized[$keyStr] = $grants;

                continue;
            }
            if (is_array($value) || $value instanceof stdClass) {
                $normalized[$keyStr] = self::normalizeQuotaSubObject($value, $keyStr);

                continue;
            }

            throw new InvalidArgumentException("Unsupported commercial quota field [$keyStr].");
        }

        // Cross-verify (and optionally derive) top-level commercial quotas against metering sources.
        if (! isset($normalized['storage_gauge']) || ! $normalized['storage_gauge'] instanceof stdClass) {
            if ($requireStorageGauge) {
                throw new InvalidArgumentException('Plane C commercial snapshot quotas require an authoritative [storage_gauge] object with [max_storage_bytes].');
            }
        } else {
            $gaugeVars = get_object_vars($normalized['storage_gauge']);
            if (! array_key_exists('max_storage_bytes', $gaugeVars)) {
                if ($requireStorageGauge) {
                    throw new InvalidArgumentException('StorageGauge must provide an authoritative 64-bit decimal string [max_storage_bytes].');
                }
            } else {
                if (! is_string($gaugeVars['max_storage_bytes'])) {
                    throw new InvalidArgumentException('StorageGauge [max_storage_bytes] must be a 64-bit decimal string.');
                }
                self::assertInt64String($gaugeVars['max_storage_bytes'], 'storage_gauge.max_storage_bytes');
                if (! array_key_exists('max_storage_bytes', $normalized)) {
                    if ($allowDerive) {
                        $normalized['max_storage_bytes'] = $gaugeVars['max_storage_bytes'];
                    }
                } elseif ($normalized['max_storage_bytes'] !== $gaugeVars['max_storage_bytes']) {
                    throw new InvalidArgumentException('Commercial quota [max_storage_bytes] does not match StorageGauge [max_storage_bytes].');
                }
            }
            if (array_key_exists('used_bytes', $gaugeVars)) {
                if (! is_string($gaugeVars['used_bytes'])) {
                    throw new InvalidArgumentException('StorageGauge [used_bytes] must be a 64-bit decimal string.');
                }
                self::assertInt64String($gaugeVars['used_bytes'], 'storage_gauge.used_bytes');
                if (array_key_exists('used_storage_bytes', $normalized)
                    && $normalized['used_storage_bytes'] !== $gaugeVars['used_bytes']) {
                    throw new InvalidArgumentException('Commercial quota [used_storage_bytes] does not match StorageGauge [used_bytes].');
                }
            }
            if (array_key_exists('remaining_bytes', $gaugeVars)) {
                if (! is_string($gaugeVars['remaining_bytes'])) {
                    throw new InvalidArgumentException('StorageGauge [remaining_bytes] must be a 64-bit decimal string.');
                }
                self::assertInt64String($gaugeVars['remaining_bytes'], 'storage_gauge.remaining_bytes');
                if (array_key_exists('remaining_storage_bytes', $normalized)
                    && $normalized['remaining_storage_bytes'] !== $gaugeVars['remaining_bytes']) {
                    throw new InvalidArgumentException('Commercial quota [remaining_storage_bytes] does not match StorageGauge [remaining_bytes].');
                }
            }
        }

        if (isset($normalized['seat_occupancy']) && $normalized['seat_occupancy'] instanceof stdClass) {
            $seatVars = get_object_vars($normalized['seat_occupancy']);
            if (array_key_exists('limit', $seatVars)) {
                if (! is_int($seatVars['limit']) || $seatVars['limit'] < 0 || $seatVars['limit'] > self::MAX_SAFE_JCS_INT) {
                    throw new InvalidArgumentException('SeatOccupancy [limit] must be a non-negative safe integer.');
                }
                if (! array_key_exists('max_concurrent_seats', $normalized)) {
                    if ($allowDerive) {
                        $normalized['max_concurrent_seats'] = $seatVars['limit'];
                    }
                } elseif ($normalized['max_concurrent_seats'] !== $seatVars['limit']) {
                    throw new InvalidArgumentException('Commercial quota [max_concurrent_seats] does not match SeatOccupancy [limit].');
                }
            }
            if (array_key_exists('occupied', $seatVars)) {
                if (! is_int($seatVars['occupied']) || $seatVars['occupied'] < 0 || $seatVars['occupied'] > self::MAX_SAFE_JCS_INT) {
                    throw new InvalidArgumentException('SeatOccupancy [occupied] must be a non-negative safe integer.');
                }
                if (array_key_exists('occupied_seats', $normalized)
                    && $normalized['occupied_seats'] !== $seatVars['occupied']) {
                    throw new InvalidArgumentException('Commercial quota [occupied_seats] does not match SeatOccupancy [occupied].');
                }
            }
        }

        if (isset($normalized['finite_grants']) && is_array($normalized['finite_grants'])) {
            $totalLimit = '0';
            $totalRemaining = '0';
            $allHaveRemaining = $normalized['finite_grants'] !== [];
            foreach ($normalized['finite_grants'] as $grantObj) {
                $grantVars = get_object_vars($grantObj);
                if (! isset($grantVars['limit_minor']) || ! is_string($grantVars['limit_minor'])) {
                    throw new InvalidArgumentException('Each FiniteGrants entry requires a 64-bit decimal string [limit_minor].');
                }
                self::assertInt64String($grantVars['limit_minor'], 'finite_grants.limit_minor');
                $totalLimit = self::addInt64Strings($totalLimit, $grantVars['limit_minor'], 'finite_grants.limit_minor');

                if (isset($grantVars['remaining_minor'])) {
                    if (! is_string($grantVars['remaining_minor'])) {
                        throw new InvalidArgumentException('FiniteGrants [remaining_minor] must be a 64-bit decimal string.');
                    }
                    self::assertInt64String($grantVars['remaining_minor'], 'finite_grants.remaining_minor');
                    if (self::compareUnsignedDecimalStrings($grantVars['remaining_minor'], $grantVars['limit_minor']) > 0) {
                        throw new InvalidArgumentException('FiniteGrants [remaining_minor] cannot exceed [limit_minor].');
                    }
                    if (isset($grantVars['used_minor'])) {
                        if (! is_string($grantVars['used_minor'])) {
                            throw new InvalidArgumentException('FiniteGrants [used_minor] must be a 64-bit decimal string.');
                        }
                        self::assertInt64String($grantVars['used_minor'], 'finite_grants.used_minor');
                        if (self::addInt64Strings($grantVars['used_minor'], $grantVars['remaining_minor'], 'finite_grants') !== $grantVars['limit_minor']) {
                            throw new InvalidArgumentException('FiniteGrants [used_minor + remaining_minor] must equal [limit_minor].');
                        }
                    }
                    $totalRemaining = self::addInt64Strings($totalRemaining, $grantVars['remaining_minor'], 'finite_grants.remaining_minor');
                } else {
                    $allHaveRemaining = false;
                }
            }

            if (! array_key_exists('monthly_ai_credits_minor', $normalized)) {
                if ($allowDerive) {
                    $normalized['monthly_ai_credits_minor'] = $totalLimit;
                }
            } elseif ($normalized['monthly_ai_credits_minor'] !== $totalLimit) {
                throw new InvalidArgumentException("Commercial quota [monthly_ai_credits_minor] does not match FiniteGrants total limit_minor [$totalLimit].");
            }

            if ($allHaveRemaining && array_key_exists('remaining_ai_credits_minor', $normalized)
                && $normalized['remaining_ai_credits_minor'] !== $totalRemaining) {
                throw new InvalidArgumentException("Commercial quota [remaining_ai_credits_minor] does not match FiniteGrants total remaining_minor [$totalRemaining].");
            }
        }

        foreach (self::REQUIRED_COMMERCIAL_QUOTA_FIELDS as $requiredField) {
            if (! array_key_exists($requiredField, $normalized) || ! is_string($normalized[$requiredField])) {
                throw new InvalidArgumentException("Plane C commercial snapshot quotas require [$requiredField] as a non-negative 64-bit decimal string.");
            }
        }

        uksort($normalized, static fn (string $a, string $b): int => strcmp(
            mb_convert_encoding($a, 'UTF-16BE', 'UTF-8'),
            mb_convert_encoding($b, 'UTF-16BE', 'UTF-8'),
        ));

        return (object) $normalized;
    }

    private static function normalizeQuotaSubObject(mixed $entry, string $contextKey): stdClass
    {
        if ($entry instanceof stdClass) {
            $vars = get_object_vars($entry);
        } elseif (is_array($entry)) {
            $vars = $entry;
        } else {
            throw new InvalidArgumentException("Snapshot quota [$contextKey] entries must be objects.");
        }

        self::assertNoFloats($vars, "quotas.$contextKey");
        foreach (['limit_minor', 'used_minor', 'remaining_minor', 'max_storage_bytes', 'used_bytes', 'remaining_bytes', 'monthly_ai_credits_minor'] as $field) {
            if (! array_key_exists($field, $vars) || $vars[$field] === null) {
                continue;
            }
            if (! is_string($vars[$field])) {
                throw new InvalidArgumentException("Snapshot quota [$contextKey.$field] must be a canonical 64-bit decimal string or null.");
            }
            self::assertInt64String($vars[$field], "$contextKey.$field");
        }

        return self::toCanonicalObject($vars);
    }

    /**
     * Validate a canonical base-10 non-negative signed 64-bit integer string [0, 9223372036854775807].
     */
    private static function assertInt64String(string $value, string $field): void
    {
        if (preg_match('/\A(?:0|[1-9][0-9]{0,18})\z/', $value) !== 1) {
            throw new InvalidArgumentException("Commercial quota [$field] must be a canonical non-negative 64-bit decimal integer string [0, 9223372036854775807].");
        }
        if (strlen($value) === 19 && strcmp($value, self::MAX_SIGNED_INT64) > 0) {
            throw new InvalidArgumentException("Commercial quota [$field] exceeds maximum signed 64-bit integer (9223372036854775807).");
        }
    }

    /**
     * Exact base-10 addition of two canonical non-negative signed 64-bit integer strings (zero floats).
     */
    private static function addInt64Strings(string $left, string $right, string $field): string
    {
        self::assertInt64String($left, $field);
        self::assertInt64String($right, $field);

        $result = self::addUnsignedDecimalStrings($left, $right);
        self::assertInt64String($result, $field);

        return $result;
    }

    /**
     * Exact base-10 subtraction of two canonical non-negative signed 64-bit integer strings (left >= right).
     */
    private static function subtractInt64Strings(string $left, string $right, string $field): string
    {
        self::assertInt64String($left, $field);
        self::assertInt64String($right, $field);
        if (self::compareUnsignedDecimalStrings($left, $right) < 0) {
            throw new InvalidArgumentException("Commercial quota [$field] cannot be negative.");
        }

        $final = self::subtractUnsignedDecimalStrings($left, $right);
        self::assertInt64String($final, $field);

        return $final;
    }

    private static function normalizeMovementDelta(mixed $value, string $field): string
    {
        if ($value === null) {
            return '0';
        }
        if (is_int($value)) {
            $normalized = (string) $value;
            self::assertSignedDecimalString($normalized, $field);

            return $normalized;
        }
        if (is_string($value)) {
            self::assertSignedDecimalString($value, $field);

            return $value;
        }

        throw new InvalidArgumentException("Commercial quota movement [$field] must be a canonical integer string.");
    }

    private static function assertSignedDecimalString(string $value, string $field): void
    {
        if (preg_match('/\A(?:0|-?[1-9][0-9]*)\z/', $value) !== 1) {
            throw new InvalidArgumentException("Commercial quota movement [$field] must be a canonical base-10 integer string.");
        }
    }

    private static function addSignedDecimalStrings(string $left, string $right, string $field): string
    {
        self::assertSignedDecimalString($left, $field);
        self::assertSignedDecimalString($right, $field);

        $leftNeg = str_starts_with($left, '-');
        $rightNeg = str_starts_with($right, '-');
        $leftAbs = $leftNeg ? substr($left, 1) : $left;
        $rightAbs = $rightNeg ? substr($right, 1) : $right;

        if ($leftNeg === $rightNeg) {
            $sumAbs = self::addUnsignedDecimalStrings($leftAbs, $rightAbs);

            return ($leftNeg && $sumAbs !== '0') ? '-'.$sumAbs : $sumAbs;
        }

        $cmp = self::compareUnsignedDecimalStrings($leftAbs, $rightAbs);
        if ($cmp === 0) {
            return '0';
        }
        if ($cmp > 0) {
            $diffAbs = self::subtractUnsignedDecimalStrings($leftAbs, $rightAbs);

            return $leftNeg ? '-'.$diffAbs : $diffAbs;
        }

        $diffAbs = self::subtractUnsignedDecimalStrings($rightAbs, $leftAbs);

        return $rightNeg ? '-'.$diffAbs : $diffAbs;
    }

    private static function subtractSignedDecimalStrings(string $left, string $right, string $field): string
    {
        self::assertSignedDecimalString($left, $field);
        self::assertSignedDecimalString($right, $field);

        $negatedRight = $right === '0'
            ? '0'
            : (str_starts_with($right, '-') ? substr($right, 1) : '-'.$right);

        return self::addSignedDecimalStrings($left, $negatedRight, $field);
    }

    private static function addUnsignedDecimalStrings(string $left, string $right): string
    {
        $i = strlen($left) - 1;
        $j = strlen($right) - 1;
        $carry = 0;
        $result = '';

        while ($i >= 0 || $j >= 0 || $carry > 0) {
            $sum = $carry;
            if ($i >= 0) {
                $sum += ord($left[$i]) - 48;
                $i--;
            }
            if ($j >= 0) {
                $sum += ord($right[$j]) - 48;
                $j--;
            }
            $result = chr(($sum % 10) + 48).$result;
            $carry = intdiv($sum, 10);
        }

        $trimmed = ltrim($result, '0');

        return $trimmed === '' ? '0' : $trimmed;
    }

    private static function subtractUnsignedDecimalStrings(string $left, string $right): string
    {
        $i = strlen($left) - 1;
        $j = strlen($right) - 1;
        $borrow = 0;
        $result = '';

        while ($i >= 0) {
            $diff = (ord($left[$i]) - 48) - $borrow - ($j >= 0 ? (ord($right[$j]) - 48) : 0);
            if ($diff < 0) {
                $diff += 10;
                $borrow = 1;
            } else {
                $borrow = 0;
            }
            $result = chr(($diff + 48) & 0xFF).$result;
            $i--;
            $j--;
        }

        $trimmed = ltrim($result, '0');

        return $trimmed === '' ? '0' : $trimmed;
    }

    /**
     * Compare two canonical non-negative integer strings without floats or int overflow.
     */
    private static function compareUnsignedDecimalStrings(string $left, string $right): int
    {
        $lenCmp = strlen($left) <=> strlen($right);
        if ($lenCmp !== 0) {
            return $lenCmp;
        }

        return strcmp($left, $right);
    }

    /**
     * @param  list<object>  $activeRevisions
     * @return array<string, object>
     */
    private static function indexActiveRevisions(array $activeRevisions): array
    {
        $indexed = [];
        foreach ($activeRevisions as $row) {
            if (! property_exists($row, 'id') || ! is_string($row->id) || trim($row->id) === '') {
                throw new InvalidArgumentException('Active bitemporal revision rows must expose a non-empty string [id].');
            }
            $indexed[Ref::normalizeId(trim($row->id))] = $row;
        }

        return $indexed;
    }

    /**
     * @param  array<string, object>  $activeById
     */
    private static function deriveFundingModeFromRevisions(array $activeById): ?string
    {
        /** @var array<string, true> $modes */
        $modes = [];
        foreach ($activeById as $row) {
            if (! property_exists($row, 'funding_mode') || ! is_string($row->funding_mode)) {
                continue;
            }
            if ($row->funding_mode === FundingMode::None->value) {
                continue;
            }
            $modes[$row->funding_mode] = true;
        }

        return $modes === [] ? null : self::deriveCommercialFundingMode($modes);
    }

    /**
     * Derive Plane C commercial funding_mode from authoritative decision/revision FundingMode values.
     *
     * @param  array<string, true>  $observedModes
     */
    private static function deriveCommercialFundingMode(array $observedModes): string
    {
        $hasDirect = isset($observedModes[FundingMode::Direct->value]);
        $hasSelfPay = isset($observedModes[FundingMode::SelfPay->value]);
        $hasDelegated = isset($observedModes[FundingMode::Delegated->value]);

        if ($hasDelegated || ($hasDirect && $hasSelfPay)) {
            return 'hybrid_partner_sponsored';
        }
        if ($hasDirect) {
            return 'direct';
        }
        if ($hasSelfPay) {
            return 'self_pay';
        }

        throw new InvalidArgumentException('Unsupported commercial funding_mode combination in authoritative decisions.');
    }

    private static function assertFundingMode(string $fundingMode): void
    {
        if (! in_array($fundingMode, self::FUNDING_MODES, true)) {
            throw new InvalidArgumentException("Unsupported funding_mode [$fundingMode].");
        }
    }

    private static function normalizePeriod(string $period, string $field): string
    {
        $trimmed = trim($period);
        if (preg_match('/\A[0-9]{4}-(?:0[1-9]|1[0-2])\z/', $trimmed) !== 1) {
            throw new InvalidArgumentException("Field [$field] must follow YYYY-MM format.");
        }

        return $trimmed;
    }

    /**
     * @param  array<string, string>  $slotPaidThrough
     */
    private static function normalizeSlotPaidThrough(array $slotPaidThrough, SlotRegistry $registry): ?stdClass
    {
        if ($slotPaidThrough === []) {
            return null;
        }

        $normalized = [];
        foreach ($slotPaidThrough as $slotKey => $period) {
            $canonicalSlot = $registry->lookup($slotKey)
                ?? (preg_match('/\Areghub:plg_[a-z0-9_]{1,46}\z/', trim($slotKey)) === 1
                    ? trim($slotKey)
                    : throw new InvalidArgumentException("Unknown slot in slot_paid_through [$slotKey]."));
            $normalized[$canonicalSlot] = self::normalizePeriod($period, "slot_paid_through.$canonicalSlot");
        }

        uksort($normalized, static fn (string $a, string $b): int => strcmp(
            mb_convert_encoding($a, 'UTF-16BE', 'UTF-8'),
            mb_convert_encoding($b, 'UTF-16BE', 'UTF-8'),
        ));

        return (object) $normalized;
    }

    private static function assertNoFloats(mixed $value, string $path): void
    {
        if (is_float($value)) {
            throw new InvalidArgumentException("Floating-point values are forbidden in Plane C snapshots at [$path].");
        }
        if (is_int($value) && ($value > self::MAX_SAFE_JCS_INT || $value < -self::MAX_SAFE_JCS_INT)) {
            throw new InvalidArgumentException("Unsafe 64-bit integer at [$path] must be encoded as a decimal string.");
        }
        if ($value instanceof stdClass) {
            foreach (get_object_vars($value) as $k => $v) {
                self::assertNoFloats($v, "$path.$k");
            }

            return;
        }
        if (is_array($value)) {
            foreach ($value as $k => $v) {
                self::assertNoFloats($v, "$path.$k");
            }
        }
    }

    private static function assertNoForbiddenEnvelopeKeys(mixed $value): void
    {
        if ($value instanceof stdClass) {
            $entries = get_object_vars($value);
        } elseif (is_array($value)) {
            $entries = $value;
        } else {
            return;
        }

        foreach ($entries as $key => $nested) {
            if (is_string($key) && in_array($key, self::FORBIDDEN_ENVELOPE_KEYS, true)) {
                throw new InvalidArgumentException("Multi-plane root envelope key [$key] is forbidden in Tariffler Plane C snapshots.");
            }
            self::assertNoForbiddenEnvelopeKeys($nested);
        }
    }

    /**
     * @param  array<array-key, mixed>  $map
     */
    private static function toCanonicalObject(array $map): stdClass
    {
        $converted = [];
        foreach ($map as $key => $value) {
            $converted[(string) $key] = self::toCanonicalValue($value);
        }
        uksort($converted, static fn (string $a, string $b): int => strcmp(
            mb_convert_encoding($a, 'UTF-16BE', 'UTF-8'),
            mb_convert_encoding($b, 'UTF-16BE', 'UTF-8'),
        ));

        return (object) $converted;
    }

    private static function toCanonicalValue(mixed $value): mixed
    {
        if ($value instanceof stdClass) {
            return self::toCanonicalObject(get_object_vars($value));
        }
        if (is_array($value)) {
            if (array_is_list($value)) {
                return array_map(self::toCanonicalValue(...), $value);
            }

            return self::toCanonicalObject($value);
        }

        return $value;
    }

    private static function assertSodium(): void
    {
        if (! extension_loaded('sodium')) {
            throw new RuntimeException('ext-sodium is required for Ed25519 snapshot signing.');
        }
    }
}
