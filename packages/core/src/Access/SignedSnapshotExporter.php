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

            $subjectVars = get_object_vars($decodedObj->subject);
            if (count($subjectVars) !== 3
                || ! is_string($subjectVars['namespace'] ?? null)
                || ! is_string($subjectVars['type'] ?? null)
                || ! is_string($subjectVars['external_id'] ?? null)) {
                return false;
            }

            $featuresObj = self::normalizeFeatures($decodedObj->features);
            $quotasObj = self::normalizeQuotas($decodedObj->quotas);
            $expectedContent = self::contentDigest(
                $decodedObj->space_id,
                $decodedObj->subject,
                $decodedObj->policy_epoch,
                $featuresObj,
                $quotasObj,
            );
            if (! hash_equals($expectedContent, $decodedObj->policy_content_sha256)) {
                return false;
            }

            [$computedRoot, $computedProofs] = self::buildMerkleTree($decodedObj);
            if ($expectedMerkleRoot !== null && ! hash_equals($computedRoot, $expectedMerkleRoot)) {
                return false;
            }

            if ($snapshot !== null) {
                if (! hash_equals($decodedObj->policy_content_sha256, $snapshot->policyContentSha256)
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

    private static function contentDigest(
        string $spaceId,
        stdClass $subject,
        int $policyEpoch,
        stdClass $features,
        stdClass $quotas,
    ): string {
        return hash('sha256', CanonicalJson::encode([
            'space_id' => $spaceId,
            'subject' => $subject,
            'policy_epoch' => $policyEpoch,
            'features' => $features,
            'quotas' => $quotas,
        ]));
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

    private static function assertSodium(): void
    {
        if (! extension_loaded('sodium')) {
            throw new RuntimeException('ext-sodium is required for Ed25519 snapshot signing.');
        }
    }
}
