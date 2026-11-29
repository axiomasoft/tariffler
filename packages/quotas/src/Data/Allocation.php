<?php

declare(strict_types=1);

namespace Tariffler\Quotas\Data;

use Tariffler\Quotas\Enums\AllocationKind;
use Tariffler\Quotas\Funding\MinorUnits;
use Tariffler\Quotas\Storage\UsageStore;

final readonly class Allocation
{
    public ?string $reservationPartId;

    public function __construct(
        public AllocationKind $kind,
        public string $quantity,
        ?string $reservationPartId = null,
    ) {
        MinorUnits::validate($quantity);
        $this->reservationPartId = $reservationPartId === null ? null : UsageStore::uuid($reservationPartId);
    }
}
