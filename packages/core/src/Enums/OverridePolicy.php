<?php

declare(strict_types=1);

namespace Tariffler\Core\Enums;

enum OverridePolicy: string
{
    case Forbidden = 'forbidden';
    case NarrowOnly = 'narrow_only';
    case Allowed = 'allowed';
}
