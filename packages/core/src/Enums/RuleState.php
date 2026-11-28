<?php

declare(strict_types=1);

namespace Tariffler\Core\Enums;

enum RuleState: string
{
    case Denied = 'denied';
    case Enabled = 'enabled';
    case Limited = 'limited';
    case Unlimited = 'unlimited';
}
