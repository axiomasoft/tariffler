<?php

declare(strict_types=1);

namespace Tariffler\Quotas\Enums;

enum PoolMode: string
{
    case FiniteGrants = 'finite_grants';
    case Unlimited = 'unlimited';
    case Seats = 'seats';
    case Capacity = 'capacity';
}
