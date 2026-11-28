<?php

declare(strict_types=1);

namespace Tariffler\Core\Enums;

enum PlanVersionState: string
{
    case Draft = 'draft';
    case Published = 'published';
    case Retired = 'retired';
}
