<?php

declare(strict_types=1);

namespace Tariffler\Core\Data;

use DateTimeImmutable;

/**
 * A grant established by the trusted host before calling the catalog.
 * Construct it after the host authorizes the actor, source and command input.
 * Use digest() with the command's input() or revocationInput() method.
 * Retirement takes an empty input array.
 */
final readonly class AdminProof
{
    public string $spaceId;

    public string $resource;

    public string $operationKey;

    public function __construct(
        public Ref $actor,
        public Ref $source,
        string $spaceId,
        public string $action,
        string $resource,
        string $operationKey,
        public string $inputDigest,
        public DateTimeImmutable $validUntil,
    ) {
        $this->spaceId = Ref::normalizeId($spaceId);
        $this->resource = Ref::normalizeId($resource);
        $this->operationKey = Ref::normalizeId($operationKey);
    }

    /** @param array<string, mixed> $input */
    public static function digest(
        Ref $actor,
        Ref $source,
        string $spaceId,
        string $action,
        string $resource,
        string $operationKey,
        int $expectedRevision,
        array $input = [],
    ): string {
        return CanonicalJson::commandDigest([
            'digest_version' => 1,
            'space_id' => $spaceId,
            'actor' => $actor,
            'source' => $source,
            'kind' => $action,
            'resource' => $resource,
            'operation_key' => $operationKey,
            'expected_revision' => $expectedRevision,
            'input' => (object) $input,
        ]);
    }
}
