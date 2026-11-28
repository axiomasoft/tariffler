<?php

declare(strict_types=1);

namespace Tariffler\Core\Enums;

enum FeatureKind: string
{
    case Boolean = 'boolean';
    case Metered = 'metered';
}
