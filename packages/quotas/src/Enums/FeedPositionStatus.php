<?php

declare(strict_types=1);

namespace Tariffler\Quotas\Enums;

enum FeedPositionStatus: string
{
    case Continuous = 'continuous';
    case MissingReceipt = 'missing_receipt';
    case PhysicalGap = 'physical_gap';
    case Conflict = 'conflict';
}
