<?php

declare(strict_types=1);

namespace Tariffler\Quotas\Data;

use Tariffler\Quotas\Funding\MinorUnits;

final readonly class DeliveryAcknowledgement
{
    /** @var numeric-string */
    public string $count;

    public function __construct(string $count, public ?string $digest, public bool $hasConflicts = false)
    {
        $this->count = MinorUnits::validate($count);
    }
}
