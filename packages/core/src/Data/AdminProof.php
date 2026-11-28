<?php

declare(strict_types=1);

namespace Tariffler\Core\Data;

use DateTimeImmutable;

/**
 * A grant established by the trusted host before calling the catalog.
 * Construct it after the host authorizes the actor, source and command input.
 * Use digest() with AssignPlan::input() or SetOverride::input() for those commands.
 * Publication and retirement take an empty input array.
 */
final readonly class AdminProof
{
    public function __construct(
        public Ref $actor,
        public Ref $source,
        public string $spaceId,
        public string $action,
        public string $resource,
        public string $operationKey,
        public string $inputDigest,
        public DateTimeImmutable $validUntil,
    ) {}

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
        return CanonicalJson::digest([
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
