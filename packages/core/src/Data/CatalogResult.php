<?php

declare(strict_types=1);

namespace Tariffler\Core\Data;

use DateTimeImmutable;

final readonly class CatalogResult
{
    public function __construct(
        public ?string $resultRef = null,
        public ?int $policyEpoch = null,
        public ?DateTimeImmutable $recordedAt = null,
        public ?string $rejection = null,
    ) {}
}
