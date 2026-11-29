<?php

declare(strict_types=1);

namespace Tariffler\Sponsorship\Coverage;

use DateTimeImmutable;
use Tariffler\Core\Storage\CatalogStore;

final readonly class CoveragePeriod
{
    public string $range;

    public function __construct(DateTimeImmutable $from, ?DateTimeImmutable $until = null)
    {
        $this->range = CatalogStore::validRange($from, $until);
    }
}
