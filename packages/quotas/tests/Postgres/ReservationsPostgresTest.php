<?php

declare(strict_types=1);

namespace Tariffler\Quotas\Tests\Postgres;

use Tariffler\Quotas\Tests\Concurrency\ReservationConcurrencyCases;

require_once __DIR__.'/../Concurrency/ReservationConcurrencyCases.php';

final class ReservationsPostgresTest extends ReservationConcurrencyCases {}
