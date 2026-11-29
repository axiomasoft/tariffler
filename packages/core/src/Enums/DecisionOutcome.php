<?php

declare(strict_types=1);

namespace Tariffler\Core\Enums;

enum DecisionOutcome: string
{
    case Allow = 'allow';
    case Deny = 'deny';
    case Unresolved = 'unresolved';
}
