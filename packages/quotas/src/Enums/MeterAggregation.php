<?php

declare(strict_types=1);

namespace Tariffler\Quotas\Enums;

enum MeterAggregation: string
{
    case Additive = 'additive';
    case SeatOccupancy = 'seat_occupancy';
    case StorageGauge = 'storage_gauge';
}
