<?php

declare(strict_types=1);

namespace Tariffler\Quotas\Data;

use Packman\Attributes\Api;

#[Api(since: '1.0')]
final readonly class PreparedReserveCommand extends PreparedReservation {}
