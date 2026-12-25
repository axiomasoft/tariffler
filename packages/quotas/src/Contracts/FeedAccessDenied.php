<?php

declare(strict_types=1);

namespace Tariffler\Quotas\Contracts;

use RuntimeException;

final class FeedAccessDenied extends RuntimeException
{
    public function __construct(public readonly string $reason = 'unauthorized_scope')
    {
        parent::__construct($reason);
    }
}
