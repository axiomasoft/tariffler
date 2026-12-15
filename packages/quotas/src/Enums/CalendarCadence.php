<?php

declare(strict_types=1);

namespace Tariffler\Quotas\Enums;

enum CalendarCadence: string
{
    case Daily = 'daily';
    case Weekly = 'weekly';
    case AcademicYear = 'academic_year';
    case Monthly = 'monthly';
    case Quarterly = 'quarterly';
    case Annual = 'annual';
}
