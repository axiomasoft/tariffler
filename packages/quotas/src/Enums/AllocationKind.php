<?php

declare(strict_types=1);

namespace Tariffler\Quotas\Enums;

enum AllocationKind: string
{
    case Included = 'included';
    case Billable = 'billable';
    case Unresolved = 'unresolved';
}
