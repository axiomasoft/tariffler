<?php

declare(strict_types=1);

namespace Tariffler\Core\Data;

use InvalidArgumentException;

final readonly class CommandIdentity
{
    public string $operationKey;

    public function __construct(
        public Ref $space,
        public Ref $source,
        public string $kind,
        string $operationKey,
        public string $inputDigest,
        public int $digestVersion = 1,
    ) {
        if ($kind === '' || $operationKey === '' || $digestVersion !== 1
            || preg_match('/\A[0-9a-f]{64}\z/', $inputDigest) !== 1) {
            throw new InvalidArgumentException('Invalid command kind, operation key or versioned SHA-256 digest.');
        }
        $this->operationKey = Ref::normalizeId($operationKey);
    }

    /**
     * Build a v1 identity from canonical payload fields. Pass exact quantities as decimal strings.
     *
     * @param  array<array-key, mixed>  $payload
     */
    public static function fromPayload(Ref $space, Ref $source, string $kind, string $operationKey, array $payload): self
    {
        return new self($space, $source, $kind, $operationKey, CanonicalJson::commandDigest([
            'digest_version' => 1,
            'space' => $space->externalId,
            'source' => $source,
            'kind' => $kind,
            'operation_key' => $operationKey,
            'input' => (object) $payload,
        ]));
    }

    public static function fromJson(Ref $space, Ref $source, string $kind, string $operationKey, string $json): self
    {
        $payload = json_decode($json, flags: JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
        if (! $payload instanceof \stdClass) {
            throw new InvalidArgumentException('A command JSON payload must be an object.');
        }

        return self::fromPayload($space, $source, $kind, $operationKey, (array) $payload);
    }
}
