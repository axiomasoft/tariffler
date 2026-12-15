<?php

declare(strict_types=1);

namespace Tariffler\Core\Licensing;

use DateTimeImmutable;
use DomainException;
use SensitiveParameter;
use stdClass;
use Tariffler\Core\Access\SignedSnapshotExporter;
use Tariffler\Core\Data\CanonicalJson;
use Tariffler\Core\Data\Ref;
use Tariffler\Core\Data\SignedSnapshot;
use Tariffler\Core\Paritone\LegacyUuidBridge;

/** Compile authenticated Plane C into a separately signed AxiomaEntitlementEnvelopeV1. */
final readonly class AxlicIssuer
{
    /** @param array<string,string> $tarifflerKeys Trusted raw Ed25519 public keys. */
    public function __construct(private array $tarifflerKeys) {}

    /**
     * @param  array<string,mixed>  $instance
     * @param  array<string,mixed>  $regcontent
     */
    public function issue(
        SignedSnapshot|stdClass $snapshot,
        string $envelopeId,
        int $instanceEnvelopeSeq,
        DateTimeImmutable $issuedAt,
        array $instance,
        array $regcontent,
        string $keyId,
        #[SensitiveParameter] string $secretKey,
    ): string {
        $source = $this->authenticate($snapshot);
        if (isset($source->issued_at, $source->expires_at)) {
            if (! is_string($source->issued_at) || ! is_string($source->expires_at)
                || $issuedAt < new DateTimeImmutable($source->issued_at) || $issuedAt >= new DateTimeImmutable($source->expires_at)) {
                throw new DomainException('SNAPSHOT_OUTSIDE_VALIDITY');
            }
        }
        $paidThrough = self::field($source, 'paidThroughPeriod', 'paid_through_period');
        if ($paidThrough !== null) {
            if (array_key_exists('paidThroughPeriod', $instance) && $instance['paidThroughPeriod'] !== $paidThrough) {
                throw new DomainException('PAID_THROUGH_CONFLICT');
            }
            $instance['paidThroughPeriod'] = $paidThrough;
        }
        $quotas = $source->quotas ?? null;
        if (! $quotas instanceof stdClass) {
            throw new DomainException('MISSING_QUOTAS');
        }
        $limits = [
            'maxActiveOrgs' => self::field($quotas, 'maxActiveOrgs', 'max_active_orgs'),
            'maxConcurrentSeats' => self::field($quotas, 'maxConcurrentSeats', 'max_concurrent_seats'),
            'maxStorageBytes' => self::field($quotas, 'maxStorageBytes', 'max_storage_bytes'),
            'monthlyAiCreditsMinor' => self::field($quotas, 'monthlyAiCreditsMinor', 'monthly_ai_credits_minor'),
        ];
        if (property_exists($quotas, 'maxActiveVenues') || property_exists($quotas, 'max_active_venues')) {
            $limits['maxActiveVenues'] = self::field($quotas, 'maxActiveVenues', 'max_active_venues');
        }
        $extra = self::field($quotas, 'extraQuotas', 'extra_quotas', 'productLimits', 'product_limits');
        if ($extra !== null) {
            $limits[property_exists($quotas, 'productLimits') || property_exists($quotas, 'product_limits')
                ? 'productLimits' : 'extraQuotas'] = $extra;
        }

        $accountPolicyEpoch = self::field($source, 'policyEpoch', 'policy_epoch');
        $metadata = $source->metadata ?? new stdClass;
        $subjectRef = $source->subject ?? new stdClass;
        if (! $metadata instanceof stdClass || ! $subjectRef instanceof stdClass) {
            throw new DomainException('INVALID_SNAPSHOT');
        }
        $revision = self::field($source, 'assignmentRevisionId', 'assignment_revision_id');
        if (is_string($revision) && Ref::isUuid($revision)) {
            $revision = LegacyUuidBridge::toPrefixedUlid('assignment_revision', $revision);
        }
        $planeC = [
            'assignmentRevisionId' => $revision,
            'tarifflerPolicyEpoch' => $accountPolicyEpoch,
            'fundingMode' => self::field($source, 'fundingMode', 'funding_mode'),
            'activeSlots' => self::field($source, 'activeSlots', 'active_slots'),
            'airgapLocalAiEd25519Pub' => self::field($source, 'airgapLocalAiEd25519Pub', 'airgap_local_ai_ed25519_pub')
                ?? self::field($metadata, 'airgap_local_ai_ed25519_pub', 'airgapLocalAiEd25519Pub'),
            'quotas' => (object) $limits,
        ];
        foreach (['scopeKey' => 'scope_key', 'scopeAttrs' => 'scope_attrs', 'slotPaidThrough' => 'slot_paid_through'] as $wire => $native) {
            $value = self::field($source, $wire, $native);
            if ($value !== null) {
                $planeC[$wire] = $value;
            }
        }
        $account = self::field($source, 'accountId', 'account_id');
        $subject = self::field($subjectRef, 'external_id', 'externalId');
        if ($subject !== null && $account !== null && $subject !== $account) {
            throw new DomainException('AMBIGUOUS_ACCOUNT');
        }
        $payload = (object) [
            'schema' => Axlic::SCHEMA,
            'productCode' => self::field($source, 'productCode', 'product_code'),
            'accountId' => $account ?? $subject,
            'envelopeId' => $envelopeId,
            'envelopeSeq' => $instanceEnvelopeSeq,
            'issuedAt' => gmdate('Y-m-d\TH:i:s\Z', $issuedAt->getTimestamp()),
            'planeAInstance' => (object) $instance,
            'planeBRegcontent' => (object) $regcontent,
            'planeCTariffler' => (object) $planeC,
        ];
        if (isset($source->edition)) {
            $payload->edition = $source->edition;
        }
        AxlicContract::validate($keyId, $payload);
        if (strlen($secretKey) !== SODIUM_CRYPTO_SIGN_SECRETKEYBYTES) {
            throw new DomainException('INVALID_SIGNING_KEY');
        }

        return CanonicalJson::encode([
            'envelopeVersion' => 1,
            'keyId' => $keyId,
            'payload' => $payload,
            'signatureEd25519' => base64_encode(sodium_crypto_sign_detached(CanonicalJson::encode($payload), $secretKey)),
        ]);
    }

    private function authenticate(SignedSnapshot|stdClass $snapshot): stdClass
    {
        if ($snapshot instanceof SignedSnapshot) {
            if (! SignedSnapshotExporter::verify($snapshot, $this->tarifflerKeys[$snapshot->keyId] ?? '')) {
                throw new DomainException('INVALID_SNAPSHOT');
            }
            $source = json_decode($snapshot->canonicalJson, flags: JSON_THROW_ON_ERROR);
        } else {
            $source = $snapshot->payload ?? null;
            $id = self::field($snapshot, 'tarifflerKeyId', 'key_id');
            $signature = self::field($snapshot, 'signatureEd25519', 'signature');
            $bytes = CanonicalJson::encode($source);
            if (! is_string($id) || ! is_string($signature)
                || (property_exists($snapshot, 'canonical_json') && $snapshot->canonical_json !== $bytes)
                || ! Axlic::authenticated($bytes, $signature, $this->tarifflerKeys[$id] ?? '')) {
                throw new DomainException('INVALID_SNAPSHOT');
            }
        }
        if (! $source instanceof stdClass || ($source->schema ?? null) !== SignedSnapshotExporter::ENVELOPE_SCHEMA) {
            throw new DomainException('INVALID_SNAPSHOT');
        }

        return $source;
    }

    private static function field(stdClass $source, string ...$aliases): mixed
    {
        $values = array_intersect_key(get_object_vars($source), array_flip($aliases));
        if (count($values) > 1) {
            throw new DomainException('AMBIGUOUS_SNAPSHOT_FIELD');
        }

        return $values === [] ? null : reset($values);
    }
}
