<?php

declare(strict_types=1);

namespace Tariffler\Core\Data;

use InvalidArgumentException;

/**
 * Signed entitlement snapshot envelope (`entitlement.snapshot.v1`), scalar/JSON-serializable.
 */
final readonly class SignedSnapshot
{
    /**
     * @param  array<string, array{leaf_hash: string, index: int, siblings: list<array{position: 'left'|'right', hash: string}>}>  $merkleProofs
     * @param  array<string, mixed>  $payload
     */
    public function __construct(
        public string $schema,
        public string $algorithm,
        public string $canonicalization,
        public string $keyId,
        public string $canonicalJson,
        public string $signature,
        public string $policyContentSha256,
        public string $merkleRoot,
        public array $merkleProofs,
        public array $payload,
    ) {}

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'schema' => $this->schema,
            'algorithm' => $this->algorithm,
            'canonicalization' => $this->canonicalization,
            'key_id' => $this->keyId,
            'canonical_json' => $this->canonicalJson,
            'signature' => $this->signature,
            'policy_content_sha256' => $this->policyContentSha256,
            'merkle_root' => $this->merkleRoot,
            'merkle_proofs' => $this->merkleProofs,
            'payload' => $this->payload,
        ];
    }

    /** @param array<string, mixed> $data */
    public static function fromArray(array $data): self
    {
        foreach (['schema', 'algorithm', 'canonicalization', 'key_id', 'canonical_json', 'signature', 'policy_content_sha256', 'merkle_root'] as $field) {
            if (! isset($data[$field]) || ! is_string($data[$field]) || $data[$field] === '') {
                throw new InvalidArgumentException("Missing signed snapshot string field [$field].");
            }
        }
        if (! isset($data['merkle_proofs']) || ! is_array($data['merkle_proofs'])
            || ! isset($data['payload']) || ! is_array($data['payload'])) {
            throw new InvalidArgumentException('Missing signed snapshot proofs or payload.');
        }

        /** @var array<string, array{leaf_hash: string, index: int, siblings: list<array{position: 'left'|'right', hash: string}>}> $proofs */
        $proofs = $data['merkle_proofs'];
        /** @var array<string, mixed> $payload */
        $payload = $data['payload'];

        /** @var string $schema */
        $schema = $data['schema'];
        /** @var string $algorithm */
        $algorithm = $data['algorithm'];
        /** @var string $canonicalization */
        $canonicalization = $data['canonicalization'];
        /** @var string $keyId */
        $keyId = $data['key_id'];
        /** @var string $canonicalJson */
        $canonicalJson = $data['canonical_json'];
        /** @var string $signature */
        $signature = $data['signature'];
        /** @var string $policyContentSha256 */
        $policyContentSha256 = $data['policy_content_sha256'];
        /** @var string $merkleRoot */
        $merkleRoot = $data['merkle_root'];

        return new self(
            $schema,
            $algorithm,
            $canonicalization,
            $keyId,
            $canonicalJson,
            $signature,
            $policyContentSha256,
            $merkleRoot,
            $proofs,
            $payload,
        );
    }
}
