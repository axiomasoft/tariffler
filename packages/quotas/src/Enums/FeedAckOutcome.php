<?php

declare(strict_types=1);

namespace Tariffler\Quotas\Enums;

enum FeedAckOutcome: string
{
    case Recorded = 'recorded';
    case Replayed = 'replayed';
    case Conflict = 'conflict';
    case LineNotFound = 'line_not_found';
}
