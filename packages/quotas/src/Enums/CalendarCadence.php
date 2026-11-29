<?php

declare(strict_types=1);

namespace Tariffler\Quotas\Enums;

enum CalendarCadence: string
{
    case Monthly = 'monthly';
    case Quarterly = 'quarterly';
    case Annual = 'annual';
}
