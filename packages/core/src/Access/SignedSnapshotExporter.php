<?php

declare(strict_types=1);

namespace Tariffler\Core\Access;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;
use RuntimeException;
use stdClass;
use Tariffler\Core\Catalog\SlotRegistry;
use Tariffler\Core\Data\CanonicalJson;
use Tariffler\Core\Data\DecisionBatch;
use Tariffler\Core\Data\Ref;
use Tariffler\Core\Data\SignedSnapshot;
use Tariffler\Core\Data\SubjectRef;
use Tariffler\Core\Enums\RuleState;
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
        'max_concurrent_seats',
        'occupied_seats',
    ];

    private const int MAX_SAFE_JCS_INT = 9_007_199_254_740_991;

    public function __construct(private DecideAccess $decide) {}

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
        $batch = $this->decide->decideMany($subject, $featureKeys, $context);
        $epoch = $batch->policyEpoch ?? 0;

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
    ): SignedSnapshot {
        self::assertSodium();
        if ($serviceKeyId === '' || $policyEpoch < 0 || $expiresAt <= $issuedAt) {
            throw new InvalidArgumentException('Snapshot requires a non-empty service key ID, non-negative policy_epoch, and expires_at > issued_at.');
        }
        if (strlen($secretKey) !== SODIUM_CRYPTO_SIGN_SECRETKEYBYTES) {
            throw new InvalidArgumentException('Ed25519 secret key length is invalid.');
        }

        $assignmentRevisionId = trim($assignmentRevisionId);
        if ($assignmentRevisionId === '') {
            throw new InvalidArgumentException('Plane C snapshot requires a non-empty assignment_revision_id.');
        }
        self::assertFundingMode($fundingMode);

        $normalizedSlots = SlotRegistry::normalizeActiveSlots($activeSlots);
        $normalizedPaidThrough = $paidThroughPeriod !== null ? self::normalizePeriod($paidThroughPeriod, 'paid_through_period') : null;
        $normalizedSlotPaidThrough = self::normalizeSlotPaidThrough($slotPaidThrough);
        $normalizedFeatures = self::normalizeFeatures($features);
        $normalizedQuotas = self::normalizeCommercialQuotas($quotas, $seatOccupancy, $storageGauge, $finiteGrants);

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
            'assignment_revision_id' => $assignmentRevisionId,
            'funding_mode' => $fundingMode,
            'active_slots' => $normalizedSlots,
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
            'assignment_revision_id' => $assignmentRevisionId,
            'policy_epoch' => $policyEpoch,
            'funding_mode' => $fundingMode,
            'active_slots' => $normalizedSlots,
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
     * Export a Plane C commercial snapshot directly from a compiled DecisionBatch.
     *
     * @param  array<string, mixed>  $quotas
     * @param  array<string, string>  $slotPaidThrough
     * @param  array<string, mixed>|null  $seatOccupancy
     * @param  array<string, mixed>|null  $storageGauge
     * @param  list<array<string, mixed>>|null  $finiteGrants
     * @param  array<string, mixed>  $metadata
     */
    public function exportCommercialFromBatch(
        SubjectRef $subject,
        DecisionBatch $batch,
        string $assignmentRevisionId,
        string $fundingMode,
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
    ): SignedSnapshot {
        $features = [];
        $activeSlots = [];
        foreach ($batch->decisions as $featureKey => $decision) {
            $keyStr = (string) $featureKey;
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
            if ($decision->outcome->value === 'allow' && SlotRegistry::has($keyStr)) {
                $activeSlots[] = SlotRegistry::resolve($keyStr);
            }
        }

        return $this->exportCommercialSnapshot(
            $subject->space->externalId,
            $subject->beneficiary,
            $assignmentRevisionId,
            $batch->policyEpoch ?? 0,
            $fundingMode,
            $activeSlots,
            $issuedAt ?? $batch->knownAt,
            $expiresAt,
            $quotas,
            $serviceKeyId,
            $secretKey,
            $paidThroughPeriod,
            $slotPaidThrough,
            $features,
            $seatOccupancy,
            $storageGauge,
            $finiteGrants,
            $metadata,
        );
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
                $quotasObj = self::normalizeCommercialQuotas($quotasRaw);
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
        $normalizedSlots = SlotRegistry::normalizeActiveSlots($slotStrings);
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
            $normalizedMap = self::normalizeSlotPaidThrough($rawMap);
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
    ): stdClass {
        $entries = $quotas instanceof stdClass ? get_object_vars($quotas) : $quotas;
        if ($seatOccupancy !== null) {
            $entries['seat_occupancy'] = $seatOccupancy;
        }
        if ($storageGauge !== null) {
            $entries['storage_gauge'] = $storageGauge;
        }
        if ($finiteGrants !== null) {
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
                self::assertLimit($value);
                $normalized[$keyStr] = $value;

                continue;
            }
            if (in_array($keyStr, self::COMMERCIAL_QUOTA_INT_FIELDS, true)) {
                if (! is_int($value) || $value < 0 || $value > self::MAX_SAFE_JCS_INT) {
                    throw new InvalidArgumentException("Commercial quota [$keyStr] must be a non-negative safe integer.");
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
        foreach (['limit_minor', 'used_minor', 'remaining_minor', 'max_storage_bytes', 'used_bytes', 'monthly_ai_credits_minor'] as $field) {
            if (! array_key_exists($field, $vars) || $vars[$field] === null) {
                continue;
            }
            if (! is_string($vars[$field])) {
                throw new InvalidArgumentException("Snapshot quota [$contextKey.$field] must be a canonical decimal string or null.");
            }
            self::assertLimit($vars[$field]);
        }

        return self::toCanonicalObject($vars);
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
    private static function normalizeSlotPaidThrough(array $slotPaidThrough): ?stdClass
    {
        if ($slotPaidThrough === []) {
            return null;
        }

        $normalized = [];
        foreach ($slotPaidThrough as $slotKey => $period) {
            $canonicalSlot = SlotRegistry::has($slotKey)
                ? SlotRegistry::resolve($slotKey)
                : (preg_match('/\Areghub:plg_[a-z0-9_]{1,46}\z/', trim($slotKey)) === 1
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
