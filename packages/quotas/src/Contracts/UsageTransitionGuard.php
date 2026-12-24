<?php

declare(strict_types=1);

namespace Tariffler\Quotas\Contracts;

use Closure;
use Illuminate\Database\PostgresConnection;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

/**
 * Bind before the first usage service is resolved. Each call covers one update attempt.
 * Grant access on the supplied transaction, invoke $update once synchronously and
 * clear access in finally. Throw to deny. Leave transaction control and retries to
 * the caller and propagate failures without performing external I/O.
 */
#[Spi(kind: SpiKind::Implement, since: '1.0')]
interface UsageTransitionGuard
{
    /** @param Closure(): void $update Reopen sealed stream windows. */
    public function reopenWindows(PostgresConnection $db, Closure $update): void;

    /** @param Closure(): void $update Compare and swap one reservation. */
    public function casReservation(PostgresConnection $db, Closure $update): void;
}
