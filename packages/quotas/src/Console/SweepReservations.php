<?php

declare(strict_types=1);

namespace Tariffler\Quotas\Console;

use DateTimeImmutable;
use InvalidArgumentException;
use stdClass;
use Tariffler\Quotas\Data\ReservationReceipt;
use Tariffler\Quotas\Enums\ReservationState;
use Tariffler\Quotas\Storage\UsageStore;
use Tariffler\Quotas\Usage\DispatchReservation;

/** A bounded sweep for the host scheduler. Candidate scans run on the primary outside the command transactions. */
final readonly class SweepReservations
{
    public function __construct(private UsageStore $store, private DispatchReservation $dispatch) {}

    /**
     * Pure fail-closed classification of a locked reservation row during a sweep.
     *
     * Returns the next state (`expired` only for `held` without an attempt, `pending_reconciliation`
     * for `dispatching` with an attempt) or a refusal reason (`stale` / `lease_not_due`).
     */
    public static function classify(
        ReservationState $expected,
        ReservationState $actual,
        int $expectedVersion,
        int $actualVersion,
        int $expectedFence,
        int $actualFence,
        ?string $dispatchAttempt,
        DateTimeImmutable $now,
        DateTimeImmutable $leaseUntil,
    ): ReservationState|string {
        if (! in_array($expected, [ReservationState::Held, ReservationState::Dispatching], true)) {
            return 'stale';
        }
        if ($actual !== $expected || $actualVersion !== $expectedVersion || $actualFence !== $expectedFence) {
            return 'stale';
        }
        if ($actual === ReservationState::Held && $dispatchAttempt !== null) {
            return 'stale';
        }
        if ($actual === ReservationState::Dispatching && ($dispatchAttempt === null || trim($dispatchAttempt) === '')) {
            return 'stale';
        }
        if ($now < $leaseUntil) {
            return 'lease_not_due';
        }

        return $actual === ReservationState::Held
            ? ReservationState::Expired
            : ReservationState::PendingReconciliation;
    }

    /** @return list<ReservationReceipt> */
    public function __invoke(int $limit = 100): array
    {
        if ($limit < 1) {
            throw new InvalidArgumentException('A sweep batch must have a positive size.');
        }
        $db = $this->store->outsideTransaction();
        /** @var iterable<stdClass&object{space_id: string, id: string, state: string, state_version: int, fence: int}> $candidates */
        $candidates = $db->table('trf_reservations')->useWritePdo()
            ->whereIn('state', [ReservationState::Held->value, ReservationState::Dispatching->value])
            ->whereRaw('lease_until <= statement_timestamp()')->orderBy('lease_until')->orderBy('id')
            ->limit($limit)->get(['space_id', 'id', 'state', 'state_version', 'fence']);
        $results = [];
        foreach ($candidates as $row) {
            $results[] = $this->dispatch->escalateExpiredDispatch(
                $row->space_id, $row->id, $row->state_version, $row->fence, ReservationState::from($row->state),
            );
        }

        return $results;
    }
}
