<?php

declare(strict_types=1);

namespace Tariffler\Quotas\Enums;

enum ReservationState: string
{
    case Held = 'held';
    case Dispatching = 'dispatching';
    case PendingReconciliation = 'pending_reconciliation';
    case Settled = 'settled';
    case Released = 'released';
    case Expired = 'expired';
}
