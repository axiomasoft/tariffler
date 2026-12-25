<?php

declare(strict_types=1);

namespace Tariffler\Core\Access;

use DateTimeImmutable;
use InvalidArgumentException;
use JsonException;
use stdClass;
use Tariffler\Core\Data\CanonicalJson;
use Tariffler\Core\Data\CompatibleSnapshot;
use Tariffler\Core\Data\SignedSnapshot;
use Tariffler\Core\Enums\SnapshotProfile;

/**
 * Explicit-profile reader for the two S03a entitlement snapshot wire formats:
 *   - `paritone_closed_v1`: closed camelCase envelope (`tarifflerKeyId`, `payload`, `signatureEd25519`)
 *   - `tariffler_php_extended_v1`: extended snake_case Tariffler `SignedSnapshot` commercial envelope
 *
 * Original bytes are never modified, renamed, or re-signed. Unknown formats, mixed envelope keys,
 * disallowed extra fields, missing required fields, and invalid signatures always fail closed.
 */
final readonly class CompatibleSnapshotReader
{
    private const string WIRE_SCHEMA = 'entitlement.snapshot.v1';

    private const int MAX_SAFE_JCS_INT = 9_007_199_254_740_991;

    private const string KEY_ID_PATTERN = '/\A[a-z0-9][a-z0-9_-]{2,63}\z/';

    private const string PRODUCT_CODE_PATTERN = '/\A[a-z][a-z0-9_-]{1,31}\z/';

    private const string ACCOUNT_ID_PATTERN = '/\A([a-z]{2,4}_)?[0-7][0-9A-HJKMNP-TV-Z]{25}\z/';

    private const string REVISION_ID_PATTERN = '/\A(trf_rev_[0-9A-HJKMNP-TV-Z]{26}|[a-z]{2,4}_[0-7][0-9A-HJKMNP-TV-Z]{25})\z/';

    private const string SLOT_PATTERN = '/\A[a-z][a-z0-9_]*:[a-z0-9_:-]+\z/';

    private const string PERIOD_PATTERN = '/\A[0-9]{4}-(0[1-9]|1[0-2])\z/';

    private const string UINT_DECIMAL_PATTERN = '/\A(0|[1-9][0-9]{0,18})\z/';

    private const string ED25519_PUB_B64_PATTERN = '/\A[A-Za-z0-9+\/]{43}=\z/';

    private const string ED25519_SIG_B64_PATTERN = '/\A[A-Za-z0-9+\/]{86}==\z/';

    /** @var list<string> */
    private const array FUNDING_MODES = ['direct', 'self_pay', 'hybrid_partner_sponsored'];

    /** @var list<string> */
    private const array CLOSED_ROOT_KEYS = ['tarifflerKeyId', 'payload', 'signatureEd25519'];

    /** @var list<string> */
    private const array CLOSED_PAYLOAD_REQUIRED = [
        'schema',
        'accountId',
        'assignmentRevisionId',
        'policyEpoch',
        'fundingMode',
        'activeSlots',
        'quotas',
    ];

    /** @var list<string> */
    private const array CLOSED_PAYLOAD_OPTIONAL = [
        'productCode',
        'slotPaidThrough',
        'airgapLocalAiEd25519Pub',
    ];

    /** @var list<string> */
    private const array CLOSED_QUOTAS_REQUIRED = [
        'maxActiveOrgs',
        'maxConcurrentSeats',
        'maxStorageBytes',
        'monthlyAiCreditsMinor',
    ];

    /** @var list<string> */
    private const array CLOSED_QUOTAS_OPTIONAL = ['productLimits'];

    /** @var list<string> */
    private const array EXTENDED_ROOT_KEYS = [
        'schema',
        'algorithm',
        'canonicalization',
        'key_id',
        'canonical_json',
        'signature',
        'policy_content_sha256',
        'merkle_root',
        'merkle_proofs',
        'payload',
    ];

    /** @var list<string> */
    private const array EXTENDED_PAYLOAD_REQUIRED = [
        'schema',
        'space_id',
        'subject',
        'assignment_revision_id',
        'policy_epoch',
        'funding_mode',
        'active_slots',
        'issued_at',
        'expires_at',
        'features',
        'quotas',
        'policy_content_sha256',
    ];

    /** @var list<string> */
    private const array EXTENDED_PAYLOAD_OPTIONAL = [
        'paid_through_period',
        'slot_paid_through',
        'metadata',
        'product_code',
        'edition',
        'scope_key',
        'scope_attrs',
        'airgap_local_ai_ed25519_pub',
    ];

    /**
     * Verify and parse raw snapshot JSON bytes strictly under the explicitly chosen profile.
     *
     * @param  array<string, string>  $trustedPublicKeys  Raw Ed25519 public keys indexed by key ID.
     */
    public static function read(
        string $rawJson,
        SnapshotProfile $profile,
        array $trustedPublicKeys,
    ): CompatibleSnapshot {
        if (! function_exists('sodium_crypto_sign_verify_detached')) {
            throw new InvalidArgumentException('ext-sodium is required to verify signed snapshots.');
        }

        try {
            $root = json_decode($rawJson, associative: false, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new InvalidArgumentException('Snapshot is not valid JSON.', previous: $e);
        }

        if (! $root instanceof stdClass) {
            throw new InvalidArgumentException('Snapshot root must be a JSON object.');
        }
        if (self::hasDuplicateKeys($rawJson, $root)) {
            throw new InvalidArgumentException('Snapshot JSON contains duplicate object keys.');
        }

        return match ($profile) {
            SnapshotProfile::ParitoneClosedV1 => self::readClosedV1($rawJson, $root, $trustedPublicKeys),
            SnapshotProfile::TarifflerPhpExtendedV1 => self::readPhpExtendedV1($rawJson, $root, $trustedPublicKeys),
        };
    }

    /**
     * @param  array<string, string>  $trustedPublicKeys
     */
    private static function readClosedV1(
        string $rawJson,
        stdClass $root,
        array $trustedPublicKeys,
    ): CompatibleSnapshot {
        $rootVars = get_object_vars($root);
        self::assertExactKeys($rootVars, self::CLOSED_ROOT_KEYS, 'closed_v1 root');
        self::assertNoFloats($root, 'closed_v1');

        $keyId = $rootVars['tarifflerKeyId'];
        $payloadObj = $rootVars['payload'];
        $signatureB64 = $rootVars['signatureEd25519'];

        if (! is_string($keyId) || preg_match(self::KEY_ID_PATTERN, $keyId) !== 1) {
            throw new InvalidArgumentException('Invalid closed_v1 tarifflerKeyId.');
        }
        if (! $payloadObj instanceof stdClass) {
            throw new InvalidArgumentException('closed_v1 payload must be a JSON object.');
        }
        if (! is_string($signatureB64) || preg_match(self::ED25519_SIG_B64_PATTERN, $signatureB64) !== 1) {
            throw new InvalidArgumentException('Invalid closed_v1 signatureEd25519.');
        }

        $payload = get_object_vars($payloadObj);
        self::assertAllowedKeys(
            $payload,
            self::CLOSED_PAYLOAD_REQUIRED,
            self::CLOSED_PAYLOAD_OPTIONAL,
            'closed_v1 payload',
        );

        if ($payload['schema'] !== self::WIRE_SCHEMA) {
            throw new InvalidArgumentException('Unsupported closed_v1 snapshot schema.');
        }

        $productCode = null;
        if (array_key_exists('productCode', $payload)) {
            if (! is_string($payload['productCode']) || preg_match(self::PRODUCT_CODE_PATTERN, $payload['productCode']) !== 1) {
                throw new InvalidArgumentException('Invalid closed_v1 productCode.');
            }
            $productCode = $payload['productCode'];
        }

        $accountId = $payload['accountId'];
        if (! is_string($accountId) || preg_match(self::ACCOUNT_ID_PATTERN, $accountId) !== 1) {
            throw new InvalidArgumentException('Invalid closed_v1 accountId.');
        }

        $revisionId = $payload['assignmentRevisionId'];
        if (! is_string($revisionId) || preg_match(self::REVISION_ID_PATTERN, $revisionId) !== 1) {
            throw new InvalidArgumentException('Invalid closed_v1 assignmentRevisionId.');
        }

        $policyEpoch = $payload['policyEpoch'];
        if (! is_int($policyEpoch) || $policyEpoch < 0 || $policyEpoch > self::MAX_SAFE_JCS_INT) {
            throw new InvalidArgumentException('Invalid closed_v1 policyEpoch.');
        }

        $fundingMode = $payload['fundingMode'];
        if (! is_string($fundingMode) || ! in_array($fundingMode, self::FUNDING_MODES, true)) {
            throw new InvalidArgumentException('Invalid closed_v1 fundingMode.');
        }

        $activeSlots = self::parseSlots($payload['activeSlots'], 'closed_v1 activeSlots');
        $slotPaidThrough = self::parseOptionalSlotPaidThrough($payload, 'slotPaidThrough', 'closed_v1');

        if (array_key_exists('airgapLocalAiEd25519Pub', $payload) && $payload['airgapLocalAiEd25519Pub'] !== null) {
            $airgapPub = $payload['airgapLocalAiEd25519Pub'];
            if (! is_string($airgapPub) || preg_match(self::ED25519_PUB_B64_PATTERN, $airgapPub) !== 1) {
                throw new InvalidArgumentException('Invalid closed_v1 airgapLocalAiEd25519Pub.');
            }
        }

        $quotas = self::parseClosedQuotas($payload['quotas']);

        $canonicalPayload = CanonicalJson::encode($payloadObj);
        self::verifyEd25519($canonicalPayload, $signatureB64, $keyId, $trustedPublicKeys);

        return new CompatibleSnapshot(
            profile: SnapshotProfile::ParitoneClosedV1,
            schema: self::WIRE_SCHEMA,
            keyId: $keyId,
            rawBytes: $rawJson,
            rawSha256: hash('sha256', $rawJson),
            verifiedCanonicalJson: $canonicalPayload,
            productCode: $productCode,
            edition: null,
            accountId: $accountId,
            spaceId: null,
            scopeKey: null,
            scopeAttrs: null,
            assignmentRevisionId: $revisionId,
            policyEpoch: $policyEpoch,
            fundingMode: $fundingMode,
            activeSlots: $activeSlots,
            issuedAt: null,
            expiresAt: null,
            paidThroughPeriod: null,
            slotPaidThrough: $slotPaidThrough,
            quotas: $quotas,
        );
    }

    /**
     * @param  array<string, string>  $trustedPublicKeys
     */
    private static function readPhpExtendedV1(
        string $rawJson,
        stdClass $root,
        array $trustedPublicKeys,
    ): CompatibleSnapshot {
        $rootVars = get_object_vars($root);
        self::assertExactKeys($rootVars, self::EXTENDED_ROOT_KEYS, 'php_extended_v1 root');

        $payloadObj = $rootVars['payload'];
        if (! $payloadObj instanceof stdClass) {
            throw new InvalidArgumentException('php_extended_v1 payload must be a JSON object.');
        }

        $payload = get_object_vars($payloadObj);
        self::assertAllowedKeys(
            $payload,
            self::EXTENDED_PAYLOAD_REQUIRED,
            self::EXTENDED_PAYLOAD_OPTIONAL,
            'php_extended_v1 payload',
        );

        $canonicalJson = $rootVars['canonical_json'];
        if (! is_string($canonicalJson) || $canonicalJson === '') {
            throw new InvalidArgumentException('php_extended_v1 canonical_json must be a non-empty string.');
        }
        if (! hash_equals(CanonicalJson::encode($payloadObj), $canonicalJson)) {
            throw new InvalidArgumentException('php_extended_v1 payload does not match canonical_json.');
        }

        $keyId = $rootVars['key_id'];
        if (! is_string($keyId) || $keyId === '') {
            throw new InvalidArgumentException('Invalid php_extended_v1 key_id.');
        }
        $publicKey = $trustedPublicKeys[$keyId] ?? null;
        if (! is_string($publicKey) || strlen($publicKey) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES) {
            throw new InvalidArgumentException("Untrusted php_extended_v1 signing key [$keyId].");
        }

        // Convert root proof maps to arrays while preserving stdClass shapes inside payload.
        $merkleProofs = json_decode(
            json_encode($rootVars['merkle_proofs'], JSON_THROW_ON_ERROR),
            associative: true,
            flags: JSON_THROW_ON_ERROR,
        );
        if (! is_array($merkleProofs)) {
            throw new InvalidArgumentException('php_extended_v1 merkle_proofs must be a JSON object.');
        }

        $snapshot = SignedSnapshot::fromArray([
            'schema' => $rootVars['schema'],
            'algorithm' => $rootVars['algorithm'],
            'canonicalization' => $rootVars['canonicalization'],
            'key_id' => $keyId,
            'canonical_json' => $canonicalJson,
            'signature' => $rootVars['signature'],
            'policy_content_sha256' => $rootVars['policy_content_sha256'],
            'merkle_root' => $rootVars['merkle_root'],
            'merkle_proofs' => $merkleProofs,
            'payload' => $payload,
        ]);

        if (! SignedSnapshotExporter::verify($snapshot, $publicKey)) {
            throw new InvalidArgumentException('php_extended_v1 snapshot failed SignedSnapshotExporter::verify().');
        }

        $metadata = ($payload['metadata'] ?? null) instanceof stdClass ? get_object_vars($payload['metadata']) : [];
        foreach (['product_code', 'edition', 'scope_key', 'scope_attrs'] as $mirrored) {
            if (array_key_exists($mirrored, $payload) && array_key_exists($mirrored, $metadata)) {
                if (CanonicalJson::encode($payload[$mirrored]) !== CanonicalJson::encode($metadata[$mirrored])) {
                    throw new InvalidArgumentException("php_extended_v1 [$mirrored] does not match metadata.$mirrored.");
                }
            }
        }

        $issuedAt = self::requireString($payload, 'issued_at', 'php_extended_v1');
        $expiresAt = self::requireString($payload, 'expires_at', 'php_extended_v1');
        if (new DateTimeImmutable($expiresAt) <= new DateTimeImmutable($issuedAt)) {
            throw new InvalidArgumentException('php_extended_v1 expires_at must be greater than issued_at.');
        }

        $subjectObj = $payload['subject'];
        if (! $subjectObj instanceof stdClass) {
            throw new InvalidArgumentException('php_extended_v1 subject must be a JSON object.');
        }
        $subjectVars = get_object_vars($subjectObj);
        $accountId = self::requireString($subjectVars, 'external_id', 'php_extended_v1 subject');

        $scopeAttrs = null;
        if (array_key_exists('scope_attrs', $payload)) {
            if (! $payload['scope_attrs'] instanceof stdClass) {
                throw new InvalidArgumentException('php_extended_v1 scope_attrs must be a JSON object.');
            }
            $scopeAttrs = [];
            foreach (get_object_vars($payload['scope_attrs']) as $k => $v) {
                if (! is_string($v)) {
                    throw new InvalidArgumentException("php_extended_v1 scope_attrs[$k] must be a string.");
                }
                $scopeAttrs[(string) $k] = $v;
            }
        }

        $quotasDecoded = json_decode(CanonicalJson::encode($payload['quotas']), associative: true, flags: JSON_THROW_ON_ERROR);
        if (! is_array($quotasDecoded)) {
            throw new InvalidArgumentException('php_extended_v1 quotas must be a JSON object.');
        }
        /** @var array<string, mixed> $quotasMap */
        $quotasMap = $quotasDecoded;

        $policyEpoch = $payload['policy_epoch'];
        if (! is_int($policyEpoch)) {
            throw new InvalidArgumentException('php_extended_v1 policy_epoch must be an integer.');
        }

        $paidThrough = null;
        if (array_key_exists('paid_through_period', $payload)) {
            $paidThrough = self::requireString($payload, 'paid_through_period', 'php_extended_v1');
        }

        return new CompatibleSnapshot(
            profile: SnapshotProfile::TarifflerPhpExtendedV1,
            schema: $snapshot->schema,
            keyId: $snapshot->keyId,
            rawBytes: $rawJson,
            rawSha256: hash('sha256', $rawJson),
            verifiedCanonicalJson: $canonicalJson,
            productCode: self::optionalString($payload, 'product_code', 'php_extended_v1'),
            edition: self::optionalString($payload, 'edition', 'php_extended_v1'),
            accountId: $accountId,
            spaceId: self::requireString($payload, 'space_id', 'php_extended_v1'),
            scopeKey: self::optionalString($payload, 'scope_key', 'php_extended_v1'),
            scopeAttrs: $scopeAttrs,
            assignmentRevisionId: self::requireString($payload, 'assignment_revision_id', 'php_extended_v1'),
            policyEpoch: $policyEpoch,
            fundingMode: self::requireString($payload, 'funding_mode', 'php_extended_v1'),
            activeSlots: self::parseSlots($payload['active_slots'], 'php_extended_v1 active_slots'),
            issuedAt: $issuedAt,
            expiresAt: $expiresAt,
            paidThroughPeriod: $paidThrough,
            slotPaidThrough: self::parseOptionalSlotPaidThrough($payload, 'slot_paid_through', 'php_extended_v1'),
            quotas: $quotasMap,
        );
    }

    /**
     * @param  array<string, string>  $trustedPublicKeys
     */
    private static function verifyEd25519(
        string $canonicalPayload,
        string $signatureB64,
        string $keyId,
        array $trustedPublicKeys,
    ): void {
        $publicKey = $trustedPublicKeys[$keyId] ?? null;
        if (! is_string($publicKey) || strlen($publicKey) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES) {
            throw new InvalidArgumentException("Untrusted closed_v1 signing key [$keyId].");
        }
        $sig = base64_decode($signatureB64, true);
        if ($sig === false
            || strlen($sig) !== SODIUM_CRYPTO_SIGN_BYTES
            || base64_encode($sig) !== $signatureB64
            || ! sodium_crypto_sign_verify_detached($sig, $canonicalPayload, $publicKey)) {
            throw new InvalidArgumentException('Invalid closed_v1 Ed25519 signature.');
        }
    }

    /**
     * @param  array<array-key, mixed>  $vars
     * @param  list<string>  $expectedKeys
     */
    private static function assertExactKeys(array $vars, array $expectedKeys, string $label): void
    {
        $actual = array_keys($vars);
        $missing = array_diff($expectedKeys, $actual);
        $extra = array_diff($actual, $expectedKeys);
        if ($missing !== []) {
            throw new InvalidArgumentException("$label missing required field(s): ".implode(', ', $missing));
        }
        if ($extra !== []) {
            throw new InvalidArgumentException("$label contains disallowed extra field(s): ".implode(', ', $extra));
        }
    }

    /**
     * @param  array<array-key, mixed>  $vars
     * @param  list<string>  $requiredKeys
     * @param  list<string>  $optionalKeys
     */
    private static function assertAllowedKeys(
        array $vars,
        array $requiredKeys,
        array $optionalKeys,
        string $label,
    ): void {
        $actual = array_keys($vars);
        $missing = array_diff($requiredKeys, $actual);
        if ($missing !== []) {
            throw new InvalidArgumentException("$label missing required field(s): ".implode(', ', $missing));
        }
        $allowed = array_merge($requiredKeys, $optionalKeys);
        $extra = array_diff($actual, $allowed);
        if ($extra !== []) {
            throw new InvalidArgumentException("$label contains disallowed extra field(s): ".implode(', ', $extra));
        }
    }

    /** @return list<string> */
    private static function parseSlots(mixed $rawSlots, string $label): array
    {
        if (! is_array($rawSlots) || ! array_is_list($rawSlots) || $rawSlots === []) {
            throw new InvalidArgumentException("$label must be a non-empty JSON array.");
        }
        $slots = [];
        $seen = [];
        foreach ($rawSlots as $slot) {
            if (! is_string($slot) || preg_match(self::SLOT_PATTERN, $slot) !== 1) {
                throw new InvalidArgumentException("$label contains invalid slot identifier.");
            }
            if (isset($seen[$slot])) {
                throw new InvalidArgumentException("$label contains duplicate slot [$slot].");
            }
            $seen[$slot] = true;
            $slots[] = $slot;
        }

        return $slots;
    }

    /**
     * @param  array<array-key, mixed>  $payload
     * @return array<string, string>|null
     */
    private static function parseOptionalSlotPaidThrough(array $payload, string $field, string $label): ?array
    {
        if (! array_key_exists($field, $payload) || $payload[$field] === null) {
            return null;
        }
        $obj = $payload[$field];
        if (! $obj instanceof stdClass) {
            throw new InvalidArgumentException("$label $field must be a JSON object or null.");
        }
        $map = [];
        foreach (get_object_vars($obj) as $slot => $period) {
            $slotKey = (string) $slot;
            if (preg_match(self::SLOT_PATTERN, $slotKey) !== 1
                || ! is_string($period)
                || preg_match(self::PERIOD_PATTERN, $period) !== 1) {
                throw new InvalidArgumentException("{$label} {$field}[{$slotKey}] is invalid.");
            }
            $map[$slotKey] = $period;
        }

        return $map;
    }

    /** @return array<string, mixed> */
    private static function parseClosedQuotas(mixed $rawQuotas): array
    {
        if (! $rawQuotas instanceof stdClass) {
            throw new InvalidArgumentException('closed_v1 quotas must be a JSON object.');
        }
        $vars = get_object_vars($rawQuotas);
        self::assertAllowedKeys($vars, self::CLOSED_QUOTAS_REQUIRED, self::CLOSED_QUOTAS_OPTIONAL, 'closed_v1 quotas');

        foreach (['maxActiveOrgs', 'maxConcurrentSeats'] as $intField) {
            $val = $vars[$intField];
            if (! is_int($val) || $val < 1 || $val > 100_000) {
                throw new InvalidArgumentException("Invalid closed_v1 quotas.$intField.");
            }
        }
        foreach (['maxStorageBytes', 'monthlyAiCreditsMinor'] as $decField) {
            $val = $vars[$decField];
            if (! is_string($val) || preg_match(self::UINT_DECIMAL_PATTERN, $val) !== 1) {
                throw new InvalidArgumentException("Invalid closed_v1 quotas.$decField.");
            }
        }

        $result = [
            'maxActiveOrgs' => $vars['maxActiveOrgs'],
            'maxConcurrentSeats' => $vars['maxConcurrentSeats'],
            'maxStorageBytes' => $vars['maxStorageBytes'],
            'monthlyAiCreditsMinor' => $vars['monthlyAiCreditsMinor'],
        ];

        if (array_key_exists('productLimits', $vars)) {
            if (! $vars['productLimits'] instanceof stdClass) {
                throw new InvalidArgumentException('closed_v1 quotas.productLimits must be a JSON object.');
            }
            $limits = [];
            foreach (get_object_vars($vars['productLimits']) as $k => $v) {
                $validInt = is_int($v) && $v >= 0 && $v <= self::MAX_SAFE_JCS_INT;
                $validStr = is_string($v) && preg_match(self::UINT_DECIMAL_PATTERN, $v) === 1;
                if (! $validInt && ! $validStr) {
                    throw new InvalidArgumentException("Invalid closed_v1 quotas.productLimits[$k].");
                }
                $limits[(string) $k] = $v;
            }
            $result['productLimits'] = $limits;
        }

        return $result;
    }

    /** @param array<array-key, mixed> $vars */
    private static function requireString(array $vars, string $key, string $label): string
    {
        $val = $vars[$key] ?? null;
        if (! is_string($val) || $val === '') {
            throw new InvalidArgumentException("$label missing required string [$key].");
        }

        return $val;
    }

    /** @param array<array-key, mixed> $vars */
    private static function optionalString(array $vars, string $key, string $label): ?string
    {
        if (! array_key_exists($key, $vars) || $vars[$key] === null) {
            return null;
        }
        $val = $vars[$key];
        if (! is_string($val) || $val === '') {
            throw new InvalidArgumentException("$label [$key] must be a non-empty string.");
        }

        return $val;
    }

    private static function assertNoFloats(mixed $value, string $path): void
    {
        if (is_float($value)) {
            throw new InvalidArgumentException("Float value forbidden at [$path].");
        }
        if ($value instanceof stdClass) {
            foreach (get_object_vars($value) as $k => $v) {
                self::assertNoFloats($v, "$path.$k");
            }
        } elseif (is_array($value)) {
            foreach ($value as $idx => $v) {
                self::assertNoFloats($v, "$path[$idx]");
            }
        }
    }

    private static function hasDuplicateKeys(string $json, stdClass $root): bool
    {
        $members = <<<'REGEX'
            ~"(?:[^"\\]++|\\.)*+"(*SKIP)(*F)|:~
            REGEX;
        $before = preg_match_all($members, $json);
        $after = preg_match_all($members, CanonicalJson::encode($root));

        return $before === false || $before !== $after;
    }
}
