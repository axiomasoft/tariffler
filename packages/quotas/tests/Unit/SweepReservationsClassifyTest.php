<?php

declare(strict_types=1);

namespace Tariffler\Quotas\Tests\Unit;

use DateTimeImmutable;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Tariffler\Quotas\Console\SweepReservations;
use Tariffler\Quotas\Enums\ReservationState;

final class SweepReservationsClassifyTest extends TestCase
{
    public function test_due_held_without_attempt_expires_and_due_dispatching_with_attempt_moves_to_pending_reconciliation(): void
    {
        $lease = new DateTimeImmutable('2026-12-25T10:00:00.000000Z');
        $atDeadline = new DateTimeImmutable('2026-12-25T10:00:00.000000Z');
        $afterDeadline = new DateTimeImmutable('2026-12-25T10:00:01.000000Z');

        self::assertSame(
            ReservationState::Expired,
            SweepReservations::classify(ReservationState::Held, ReservationState::Held, 1, 1, 1, 1, null, $atDeadline, $lease),
        );
        self::assertSame(
            ReservationState::Expired,
            SweepReservations::classify(ReservationState::Held, ReservationState::Held, 2, 2, 2, 2, null, $afterDeadline, $lease),
        );
        self::assertSame(
            ReservationState::PendingReconciliation,
            SweepReservations::classify(ReservationState::Dispatching, ReservationState::Dispatching, 2, 2, 2, 2, 'attempt-1', $atDeadline, $lease),
        );
        self::assertSame(
            ReservationState::PendingReconciliation,
            SweepReservations::classify(ReservationState::Dispatching, ReservationState::Dispatching, 3, 3, 3, 3, 'attempt-1', $afterDeadline, $lease),
        );
    }

    public function test_not_yet_due_lease_returns_lease_not_due_without_transition(): void
    {
        $now = new DateTimeImmutable('2026-12-25T09:59:59.999999Z');
        $lease = new DateTimeImmutable('2026-12-25T10:00:00.000000Z');

        self::assertSame(
            'lease_not_due',
            SweepReservations::classify(ReservationState::Held, ReservationState::Held, 1, 1, 1, 1, null, $now, $lease),
        );
        self::assertSame(
            'lease_not_due',
            SweepReservations::classify(ReservationState::Dispatching, ReservationState::Dispatching, 2, 2, 2, 2, 'attempt-1', $now, $lease),
        );
    }

    #[TestWith([ReservationState::Held, ReservationState::Held, 1, 2, 1, 1, null])]
    #[TestWith([ReservationState::Held, ReservationState::Held, 1, 1, 1, 2, null])]
    #[TestWith([ReservationState::Held, ReservationState::Dispatching, 1, 1, 1, 1, 'attempt-1'])]
    #[TestWith([ReservationState::Held, ReservationState::Dispatching, 1, 2, 1, 2, 'attempt-1'])]
    #[TestWith([ReservationState::Held, ReservationState::Expired, 1, 2, 1, 2, null])]
    #[TestWith([ReservationState::Held, ReservationState::Released, 1, 2, 1, 2, null])]
    #[TestWith([ReservationState::Dispatching, ReservationState::PendingReconciliation, 2, 3, 2, 3, 'attempt-1'])]
    #[TestWith([ReservationState::Dispatching, ReservationState::Settled, 2, 3, 2, 3, 'attempt-1'])]
    #[TestWith([ReservationState::Dispatching, ReservationState::Released, 2, 3, 2, 3, 'attempt-1'])]
    #[TestWith([ReservationState::PendingReconciliation, ReservationState::PendingReconciliation, 3, 3, 3, 3, 'attempt-1'])]
    #[TestWith([ReservationState::Expired, ReservationState::Expired, 2, 2, 2, 2, null])]
    #[TestWith([ReservationState::Held, ReservationState::Held, 1, 1, 1, 1, 'attempt-1'])]
    #[TestWith([ReservationState::Dispatching, ReservationState::Dispatching, 2, 2, 2, 2, null])]
    #[TestWith([ReservationState::Dispatching, ReservationState::Dispatching, 2, 2, 2, 2, '   '])]
    public function test_stale_coordinates_unexpected_states_and_invalid_attempt_invariants_fail_closed(
        ReservationState $expected,
        ReservationState $actual,
        int $expectedVersion,
        int $actualVersion,
        int $expectedFence,
        int $actualFence,
        ?string $attempt,
    ): void {
        $now = new DateTimeImmutable('2026-12-25T10:00:05.000000Z');
        $lease = new DateTimeImmutable('2026-12-25T10:00:00.000000Z');

        self::assertSame(
            'stale',
            SweepReservations::classify($expected, $actual, $expectedVersion, $actualVersion, $expectedFence, $actualFence, $attempt, $now, $lease),
        );
    }
}
