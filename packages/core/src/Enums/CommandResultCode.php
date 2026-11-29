<?php

declare(strict_types=1);

namespace Tariffler\Core\Enums;

enum CommandResultCode: string
{
    case Succeeded = 'succeeded';
    case Rejected = 'rejected';
    case IdempotencyConflict = 'idempotency_conflict';
    case Busy = 'busy';
}
