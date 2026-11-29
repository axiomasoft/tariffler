<?php

declare(strict_types=1);

namespace Tariffler\Core\Enums;

enum EvidenceOutcome: string
{
    case Allow = 'allow';
    case Deny = 'deny';
    case Unavailable = 'unavailable';
}
