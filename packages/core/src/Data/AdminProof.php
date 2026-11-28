<?php

declare(strict_types=1);

namespace Tariffler\Core\Data;

use DateTimeImmutable;

/**
 * A grant established by the trusted host before calling the catalog.
 * Construct it after the host authorizes the actor and the command input.
 */
final readonly class AdminProof
{
    public function __construct(
        public Ref $actor,
        public string $spaceId,
        public string $action,
        public string $resource,
        public string $operationKey,
        public DateTimeImmutable $validUntil,
    ) {}
}
