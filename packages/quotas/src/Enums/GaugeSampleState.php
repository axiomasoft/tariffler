<?php

declare(strict_types=1);

namespace Tariffler\Quotas\Enums;

enum GaugeSampleState: string
{
    case Active = 'active';
    case Retracted = 'retracted';
}
