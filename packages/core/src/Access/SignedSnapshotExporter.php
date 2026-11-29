<?php

declare(strict_types=1);

namespace Tariffler\Core\Access;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;
use RuntimeException;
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
            $features[$featureKey] = [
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
        $subjectPayload = [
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
            'features' => $normalizedFeatures === [] ? (object) [] : $normalizedFeatures,
            'quotas' => $normalizedQuotas === [] ? (object) [] : $normalizedQuotas,
            'policy_content_sha256' => $contentSha,
        ];

        $canonicalJson = CanonicalJson::encode($payload);
        /** @var array<string, mixed> $decodedPayload */
        $decodedPayload = json_decode($canonicalJson, true, flags: JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
        $signature = base64_encode(sodium_crypto_sign_detached($canonicalJson, $secretKey));
        [$merkleRoot, $merkleProofs] = self::buildMerkleTree($decodedPayload);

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

        if ($snapshotOrCanonicalJson instanceof SignedSnapshot) {
            if ($snapshotOrCanonicalJson->schema !== self::ENVELOPE_SCHEMA
                || $snapshotOrCanonicalJson->algorithm !== self::ALGORITHM
                || $snapshotOrCanonicalJson->canonicalization !== self::CANONICALIZATION) {
                return false;
            }
            $canonicalJson = $snapshotOrCanonicalJson->canonicalJson;
            $signatureBase64 ??= $snapshotOrCanonicalJson->signature;
            $expectedMerkleRoot ??= $snapshotOrCanonicalJson->merkleRoot;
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
            $decodedObj = json_decode($canonicalJson, false, flags: JSON_THROW_ON_ERROR);
            if (! $decodedObj instanceof \stdClass) {
                return false;
            }
            if (! hash_equals(CanonicalJson::encode($decodedObj), $canonicalJson)) {
                return false;
            }
            /** @var array<string, mixed> $decoded */
            $decoded = json_decode($canonicalJson, true, flags: JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
            if (($decoded['schema'] ?? null) !== self::ENVELOPE_SCHEMA
                || ! is_string($decoded['space_id'] ?? null)
                || ! is_array($decoded['subject'] ?? null)
                || ! is_int($decoded['policy_epoch'] ?? null)
                || $decoded['policy_epoch'] < 0
                || ! is_string($decoded['issued_at'] ?? null)
                || ! is_string($decoded['expires_at'] ?? null)
                || ! is_array($decoded['features'] ?? null)
                || ! is_array($decoded['quotas'] ?? null)
                || ! is_string($decoded['policy_content_sha256'] ?? null)) {
                return false;
            }

            /** @var array<string, array<string, mixed>> $features */
            $features = $decoded['features'];
            /** @var array<string, array<string, mixed>> $quotas */
            $quotas = $decoded['quotas'];
            self::normalizeFeatures($features);
            self::normalizeQuotas($quotas);

            /** @var array{namespace: string, type: string, external_id: string} $subjectPayload */
            $subjectPayload = $decoded['subject'];
            $expectedContent = self::contentDigest(
                $decoded['space_id'],
                $subjectPayload,
                $decoded['policy_epoch'],
                $features,
                $quotas,
            );
            if (! hash_equals($expectedContent, $decoded['policy_content_sha256'])) {
                return false;
            }

            if ($expectedMerkleRoot !== null) {
                [$computedRoot] = self::buildMerkleTree($decoded);
                if (! hash_equals($computedRoot, $expectedMerkleRoot)) {
                    return false;
                }
            }

            return sodium_crypto_sign_verify_detached($rawSignature, $canonicalJson, $publicKey);
        } catch (Throwable) {
            return false;
        }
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
     * @param  array<string, array<string, mixed>>  $features
     * @return array<string, array<string, mixed>>
     */
    private static function normalizeFeatures(array $features): array
    {
        ksort($features, SORT_STRING);
        foreach ($features as $key => $entry) {
            if ($key === '') {
                throw new InvalidArgumentException('Snapshot feature keys must be non-empty strings.');
            }
            $state = $entry['rule_state'] ?? null;
            $limit = $entry['limit_minor'] ?? null;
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
        }

        return $features;
    }

    /**
     * @param  array<string, array<string, mixed>>  $quotas
     * @return array<string, array<string, mixed>>
     */
    private static function normalizeQuotas(array $quotas): array
    {
        ksort($quotas, SORT_STRING);
        foreach ($quotas as $key => $entry) {
            if ($key === '') {
                throw new InvalidArgumentException('Snapshot quota keys must be non-empty strings.');
            }
            foreach (['limit_minor', 'used_minor', 'remaining_minor'] as $field) {
                if (! array_key_exists($field, $entry) || $entry[$field] === null) {
                    continue;
                }
                if (! is_string($entry[$field])) {
                    throw new InvalidArgumentException("Snapshot quota [$field] must be a canonical decimal string or null.");
                }
                self::assertLimit($entry[$field]);
            }
        }

        return $quotas;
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
     * @param  array{namespace: string, type: string, external_id: string}  $subject
     * @param  array<string, array<string, mixed>>  $features
     * @param  array<string, array<string, mixed>>  $quotas
     */
    private static function contentDigest(
        string $spaceId,
        array $subject,
        int $policyEpoch,
        array $features,
        array $quotas,
    ): string {
        return hash('sha256', CanonicalJson::encode([
            'space_id' => $spaceId,
            'subject' => $subject,
            'policy_epoch' => $policyEpoch,
            'features' => $features === [] ? (object) [] : $features,
            'quotas' => $quotas === [] ? (object) [] : $quotas,
        ]));
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array{string, array<string, array{leaf_hash: string, index: int, siblings: list<array{position: 'left'|'right', hash: string}>}>}
     */
    private static function buildMerkleTree(array $payload): array
    {
        $leaves = [
            'meta.schema' => $payload['schema'],
            'meta.space_id' => $payload['space_id'],
            'meta.subject' => $payload['subject'],
            'meta.policy_epoch' => $payload['policy_epoch'],
            'meta.issued_at' => $payload['issued_at'],
            'meta.expires_at' => $payload['expires_at'],
            'meta.policy_content_sha256' => $payload['policy_content_sha256'],
        ];
        /** @var array<string, mixed> $features */
        $features = is_array($payload['features'] ?? null) ? $payload['features'] : [];
        ksort($features, SORT_STRING);
        foreach ($features as $key => $value) {
            $leaves['features.'.$key] = $value;
        }
        /** @var array<string, mixed> $quotas */
        $quotas = is_array($payload['quotas'] ?? null) ? $payload['quotas'] : [];
        ksort($quotas, SORT_STRING);
        foreach ($quotas as $key => $value) {
            $leaves['quotas.'.$key] = $value;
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

    private static function assertSodium(): void
    {
        if (! extension_loaded('sodium')) {
            throw new RuntimeException('ext-sodium is required for Ed25519 snapshot signing.');
        }
    }
}
