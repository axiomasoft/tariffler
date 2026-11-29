<?php

declare(strict_types=1);

namespace Tariffler\Core\Data;

use InvalidArgumentException;

final readonly class Ref
{
    public string $externalId;

    public function __construct(
        public string $namespace,
        public string $type,
        string $externalId,
    ) {
        foreach ([$namespace, $type, $externalId] as $part) {
            if ($part === '' || str_contains($part, "\0") || preg_match('//u', $part) !== 1) {
                throw new InvalidArgumentException('Ref parts must be nonempty UTF-8 strings without NUL.');
            }
        }
        $this->externalId = self::normalizeId($externalId);
    }

    /**
     * @return ($value is null ? null : string)
     *
     * @internal
     */
    public static function normalizeId(?string $value): ?string
    {
        return $value !== null && self::isUuid($value) ? strtolower($value) : $value;
    }

    /** @internal */
    public static function isUuid(string $value): bool
    {
        return preg_match('/\A[0-9a-f]{8}-(?:[0-9a-f]{4}-){3}[0-9a-f]{12}\z/i', $value) === 1;
    }

    /** @internal */
    public static function fromKey(?string $value): ?self
    {
        if ($value === null) {
            return null;
        }
        /** @var object{namespace: string, type: string, external_id: string} $ref */
        $ref = json_decode($value, flags: JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);

        return new self($ref->namespace, $ref->type, $ref->external_id);
    }

    /** @internal */
    public function key(): string
    {
        return CanonicalJson::encode($this);
    }
}
