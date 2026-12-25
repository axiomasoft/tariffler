<?php

declare(strict_types=1);

namespace Tariffler\Quotas\Usage;

use DateMalformedStringException;
use DateTimeImmutable;
use InvalidArgumentException;
use stdClass;
use Tariffler\Core\Data\CanonicalJson;
use Tariffler\Core\Data\Ref;
use Tariffler\Core\Storage\CatalogStore;
use Tariffler\Quotas\Enums\AllocationKind;
use Tariffler\Quotas\Enums\ReservationState;
use Tariffler\Quotas\Funding\MinorUnits;
use Tariffler\Quotas\Storage\LockOrder;

/**
 * Pure, lock-free settlement split, version-guard, and movement planner.
 *
 * Operates strictly on explicit immutable values with canonical numeric(38,0) bcmath
 * arithmetic. Performs no SQL, acquires no locks, boots no framework services, and
 * never mutates input arrays or a supplied previous plan.
 *
 * @phpstan-type ReservationSnapshot array{
 *     id: string,
 *     work_ref: ?string,
 *     state: string,
 *     state_version: int,
 *     fence: int,
 *     dispatch_attempt: ?string,
 *     snapshot_id: string
 * }
 * @phpstan-type WindowSnapshot array{
 *     id: string,
 *     starts_at: string,
 *     ends_at: string,
 *     period_ref?: ?string
 * }
 * @phpstan-type DecisionSnapshot array{
 *     id: string,
 *     meter_id: string,
 *     unit: string,
 *     included_max: string,
 *     billable_max: string,
 *     period_ref: string,
 *     commercial_window_id?: ?string,
 *     windows: list<WindowSnapshot>,
 *     binding_windows?: list<string>
 * }
 * @phpstan-type ReservationPartSnapshot array{
 *     id: string,
 *     pool_id: ?string,
 *     grant_id: ?string,
 *     binding_window_id: ?string,
 *     consent_window_id: ?string,
 *     included_max: string,
 *     billable_max: string,
 *     grant_expires_at?: ?string,
 *     grant_voided_at?: ?string
 * }
 * @phpstan-type PlannedAllocation array{
 *     slice_key: string,
 *     kind: AllocationKind::Included|AllocationKind::Billable|AllocationKind::Unresolved,
 *     quantity: numeric-string,
 *     reason: ?string,
 *     reservation_part_id: ?string,
 *     pool_id: ?string,
 *     grant_id: ?string,
 *     binding_window_id: ?string,
 *     consent_window_id: ?string
 * }
 * @phpstan-type PlannedMovement array{
 *     match_key: string,
 *     kind: 'settle',
 *     pool_id: ?string,
 *     grant_id: ?string,
 *     binding_window_id: ?string,
 *     consent_window_id: ?string,
 *     delta_held: numeric-string,
 *     delta_used: numeric-string,
 *     delta_expired: numeric-string,
 *     cap_held_delta: numeric-string,
 *     cap_used_delta: numeric-string,
 *     limit_held_delta: numeric-string,
 *     limit_used_delta: numeric-string
 * }
 * @phpstan-type PlannedOutbox array{
 *     window_id: ?string,
 *     period_ref: string,
 *     quantity: numeric-string,
 *     export_revision: '1'
 * }
 * @phpstan-type SettlePlan array{
 *     ok: bool,
 *     reason: ?string,
 *     settlement_version: string,
 *     expected_settlement_version: ?string,
 *     reservation_id: string,
 *     state_version: int,
 *     fence: int,
 *     period_ref: string,
 *     quantity: string,
 *     included: numeric-string,
 *     billable: numeric-string,
 *     unresolved: numeric-string,
 *     released_included: numeric-string,
 *     released_billable: numeric-string,
 *     released_total: numeric-string,
 *     export_quantity: ?numeric-string,
 *     new_billable_lines: int,
 *     allocations: list<PlannedAllocation>,
 *     movements: list<PlannedMovement>,
 *     outbox: ?PlannedOutbox,
 *     retained_previous_plan: bool,
 *     effective_plan: ?array<string, mixed>
 * }
 */
final class SettlePlanner
{
    /**
     * Compute a deterministic canonical version digest of the settleable reservation state.
     *
     * @param  list<ReservationPartSnapshot|stdClass>  $parts
     */
    public static function settlementVersion(
        string $reservationId,
        string $state,
        int $stateVersion,
        int $fence,
        ?string $dispatchAttempt,
        string $snapshotId,
        array $parts,
    ): string {
        $normalizedParts = [];
        foreach ($parts as $part) {
            $p = self::normalizePart($part);
            $normalizedParts[] = [
                'id' => $p['id'],
                'pool_id' => $p['pool_id'],
                'grant_id' => $p['grant_id'],
                'binding_window_id' => $p['binding_window_id'],
                'consent_window_id' => $p['consent_window_id'],
                'included_max' => $p['included_max'],
                'billable_max' => $p['billable_max'],
            ];
        }

        return CanonicalJson::commandDigest([
            'reservation_id' => Ref::normalizeId($reservationId),
            'state' => $state,
            'state_version' => $stateVersion,
            'fence' => $fence,
            'dispatch_attempt' => $dispatchAttempt,
            'snapshot_id' => Ref::normalizeId($snapshotId),
            'parts' => $normalizedParts,
        ]);
    }

    /**
     * Verify that the locked stream windows match the exact original window IDs recorded in the snapshot.
     *
     * @param  list<object>  $lockedWindows
     * @param  list<object>  $snapshotWindows
     */
    public static function sameWindowSet(array $lockedWindows, array $snapshotWindows): bool
    {
        if ($snapshotWindows === [] || count($lockedWindows) !== count($snapshotWindows)) {
            return false;
        }
        $lockedIds = LockOrder::sortIds(array_values(array_filter(array_column($lockedWindows, 'id'), 'is_string')));
        $snapshotIds = LockOrder::sortIds(array_values(array_filter(array_column($snapshotWindows, 'id'), 'is_string')));

        return count($lockedIds) === count($snapshotWindows) && $lockedIds === $snapshotIds;
    }

    /**
     * Plan settlement allocations, unused-hold release, movements, and outbox effect without DB access or locks.
     *
     * On any conflict, non-final fact, foreign attempt, stale state, or version mismatch, returns
     * zero allocations, zero movements, null outbox, and retains $previousPlan unchanged.
     *
     * @param  ReservationSnapshot  $reservation
     * @param  DecisionSnapshot  $snapshot
     * @param  list<ReservationPartSnapshot|stdClass>  $parts
     * @param  array<string, mixed>|null  $previousPlan
     * @return SettlePlan
     */
    public static function plan(
        string $quantity,
        bool $final,
        ?string $workRef,
        ?string $attempt,
        string $meterId,
        string $unit,
        DateTimeImmutable|string $factFrom,
        DateTimeImmutable|string $factUntil,
        DateTimeImmutable|string $settledAt,
        array $reservation,
        array $snapshot,
        array $parts,
        ?string $expectedSettlementVersion = null,
        ?int $expectedStateVersion = null,
        ?int $expectedFence = null,
        ?array $previousPlan = null,
        ?string $factSnapshotId = null,
    ): array {
        $reservationId = Ref::normalizeId($reservation['id']);
        $snapshotId = Ref::normalizeId($snapshot['id']);
        $reservationSnapshotId = Ref::normalizeId($reservation['snapshot_id']);
        $normalizedMeterId = Ref::normalizeId($meterId);
        $snapshotMeterId = Ref::normalizeId($snapshot['meter_id']);
        $normalizedFactSnapshotId = Ref::normalizeId($factSnapshotId);

        $normalizedParts = array_map(static fn (array|stdClass $part): array => self::normalizePart($part), $parts);
        $actualVersion = self::settlementVersion(
            $reservationId,
            $reservation['state'],
            $reservation['state_version'],
            $reservation['fence'],
            $reservation['dispatch_attempt'],
            $reservationSnapshotId,
            $normalizedParts,
        );

        $reject = static fn (string $reason): array => [
            'ok' => false,
            'reason' => $reason,
            'settlement_version' => $actualVersion,
            'expected_settlement_version' => $expectedSettlementVersion,
            'reservation_id' => $reservationId,
            'state_version' => $reservation['state_version'],
            'fence' => $reservation['fence'],
            'period_ref' => $snapshot['period_ref'],
            'quantity' => $quantity,
            'included' => '0',
            'billable' => '0',
            'unresolved' => '0',
            'released_included' => '0',
            'released_billable' => '0',
            'released_total' => '0',
            'export_quantity' => null,
            'new_billable_lines' => 0,
            'allocations' => [],
            'movements' => [],
            'outbox' => null,
            'retained_previous_plan' => $previousPlan !== null,
            'effective_plan' => $previousPlan,
        ];

        $parsedQuantity = self::parseQuantity($quantity);
        if ($parsedQuantity === null) {
            return $reject('invalid_quantity');
        }
        $includedMax = self::parseQuantity($snapshot['included_max']);
        $billableMax = self::parseQuantity($snapshot['billable_max']);
        if ($includedMax === null || $billableMax === null) {
            return $reject('invalid_snapshot_maximum');
        }

        $from = self::parseInstant($factFrom);
        $until = self::parseInstant($factUntil);
        $at = self::parseInstant($settledAt);
        if (! $from instanceof DateTimeImmutable || ! $until instanceof DateTimeImmutable || ! $at instanceof DateTimeImmutable || $from >= $until) {
            return $reject('conflict');
        }

        if ($workRef === null || $workRef !== $reservation['work_ref']
            || $attempt === null || $attempt !== $reservation['dispatch_attempt']
            || $normalizedMeterId !== $snapshotMeterId
            || $unit !== $snapshot['unit']
            || ($normalizedFactSnapshotId !== null && $normalizedFactSnapshotId !== $snapshotId)
            || $snapshot['windows'] === []) {
            return $reject('conflict');
        }
        foreach ($snapshot['windows'] as $window) {
            $winStart = self::parseInstant($window['starts_at']);
            $winEnd = self::parseInstant($window['ends_at']);
            if (! $winStart instanceof DateTimeImmutable || ! $winEnd instanceof DateTimeImmutable
                || $from < $winStart || $until > $winEnd) {
                return $reject('conflict');
            }
        }
        foreach ($normalizedParts as $part) {
            if (self::parseInstant($part['grant_expires_at']) === false
                || self::parseInstant($part['grant_voided_at']) === false) {
                return $reject('invalid_grant_timestamp');
            }
        }

        if (! $final) {
            return $reject('fact_not_final');
        }
        if (! in_array($reservation['state'], [ReservationState::Dispatching->value, ReservationState::PendingReconciliation->value], true)) {
            return $reject('stale');
        }
        if ($expectedStateVersion !== null && $expectedStateVersion !== $reservation['state_version']) {
            return $reject('version_conflict');
        }
        if ($expectedFence !== null && $expectedFence !== $reservation['fence']) {
            return $reject('version_conflict');
        }
        if ($expectedSettlementVersion !== null && ! hash_equals($expectedSettlementVersion, $actualVersion)) {
            return $reject('version_conflict');
        }

        /** @var numeric-string $heldIncluded */
        $heldIncluded = '0';
        /** @var numeric-string $heldBillable */
        $heldBillable = '0';
        foreach ($normalizedParts as $part) {
            if ($part['pool_id'] !== null) {
                $heldIncluded = bcadd($heldIncluded, $part['included_max'], 0);
            } else {
                $heldBillable = bcadd($heldBillable, $part['billable_max'], 0);
            }
        }

        $split = (new AllocateUsage)->allocate(
            $parsedQuantity,
            $includedMax,
            $billableMax,
            '0',
            '0',
            $heldIncluded,
            $heldBillable,
        );

        $allocations = [];
        if ($split['unresolved'] !== '0') {
            $allocations[] = [
                'slice_key' => 'unresolved',
                'kind' => AllocationKind::Unresolved,
                'quantity' => $split['unresolved'],
                'reason' => $split['reason'],
                'reservation_part_id' => null,
                'pool_id' => null,
                'grant_id' => null,
                'binding_window_id' => null,
                'consent_window_id' => null,
            ];
        }

        $remainingAdd = ['included' => $split['included'], 'billable' => $split['billable']];
        /** @var numeric-string $totalHeldDelta */
        $totalHeldDelta = '0';
        /** @var numeric-string $totalUsedDelta */
        $totalUsedDelta = '0';
        /** @var array<string, numeric-string> $partsHeldByWindow */
        $partsHeldByWindow = [];
        /** @var array<string, numeric-string> $partsUsedByWindow */
        $partsUsedByWindow = [];
        $movements = [];

        foreach ($normalizedParts as $part) {
            $isIncluded = $part['pool_id'] !== null;
            $kind = $isIncluded ? AllocationKind::Included : AllocationKind::Billable;
            $kindKey = $kind->value;
            $held = $isIncluded ? $part['included_max'] : $part['billable_max'];
            $used = MinorUnits::min($remainingAdd[$kindKey], $held);
            $remainingAdd[$kindKey] = bcsub($remainingAdd[$kindKey], $used, 0);

            if ($used !== '0') {
                $allocations[] = [
                    'slice_key' => $part['id'],
                    'kind' => $kind,
                    'quantity' => $used,
                    'reason' => null,
                    'reservation_part_id' => $part['id'],
                    'pool_id' => $part['pool_id'],
                    'grant_id' => $part['grant_id'],
                    'binding_window_id' => $part['binding_window_id'],
                    'consent_window_id' => $part['consent_window_id'],
                ];
            }

            if ($used === '0' && $held === '0') {
                continue;
            }

            $heldDelta = bcsub('0', $held, 0);
            if ($isIncluded) {
                $totalHeldDelta = bcadd($totalHeldDelta, $heldDelta, 0);
                $totalUsedDelta = bcadd($totalUsedDelta, $used, 0);
                if ($part['binding_window_id'] !== null) {
                    $partsHeldByWindow[$part['binding_window_id']] = bcadd($partsHeldByWindow[$part['binding_window_id']] ?? '0', $heldDelta, 0);
                    $partsUsedByWindow[$part['binding_window_id']] = bcadd($partsUsedByWindow[$part['binding_window_id']] ?? '0', $used, 0);
                }
            }

            $expired = self::grantClosed($part['grant_expires_at'], $part['grant_voided_at'], $at)
                ? MinorUnits::max('0', bcsub($held, $used, 0))
                : '0';

            $deltaHeld = $isIncluded ? $heldDelta : '0';
            $deltaUsed = $isIncluded ? $used : '0';
            $capHeldDelta = $isIncluded ? '0' : $heldDelta;
            $capUsedDelta = $isIncluded ? '0' : $used;
            $limitHeldDelta = $part['binding_window_id'] === null ? '0' : $deltaHeld;
            $limitUsedDelta = $part['binding_window_id'] === null ? '0' : $deltaUsed;

            $movements[] = [
                'match_key' => self::movementMatchKey(
                    'settle',
                    $part['pool_id'],
                    $part['grant_id'],
                    $part['binding_window_id'],
                    $part['consent_window_id'],
                    $deltaHeld,
                    $deltaUsed,
                    $expired,
                    $capHeldDelta,
                    $capUsedDelta,
                    $limitHeldDelta,
                    $limitUsedDelta,
                ),
                'kind' => 'settle',
                'pool_id' => $part['pool_id'],
                'grant_id' => $part['grant_id'],
                'binding_window_id' => $part['binding_window_id'],
                'consent_window_id' => $part['consent_window_id'],
                'delta_held' => $deltaHeld,
                'delta_used' => $deltaUsed,
                'delta_expired' => $expired,
                'cap_held_delta' => $capHeldDelta,
                'cap_used_delta' => $capUsedDelta,
                'limit_held_delta' => $limitHeldDelta,
                'limit_used_delta' => $limitUsedDelta,
            ];
        }

        $bindingWindowIds = LockOrder::sortIds(array_merge(
            $snapshot['binding_windows'] ?? [],
            array_values(array_filter(array_column($normalizedParts, 'binding_window_id'), 'is_string')),
        ));
        if ($bindingWindowIds !== [] && ($totalHeldDelta !== '0' || $totalUsedDelta !== '0')) {
            foreach ($bindingWindowIds as $winId) {
                $missingHeld = bcsub($totalHeldDelta, $partsHeldByWindow[$winId] ?? '0', 0);
                $missingUsed = bcsub($totalUsedDelta, $partsUsedByWindow[$winId] ?? '0', 0);
                if ($missingHeld === '0' && $missingUsed === '0') {
                    continue;
                }
                $movements[] = [
                    'match_key' => self::movementMatchKey(
                        'settle',
                        null,
                        null,
                        $winId,
                        null,
                        '0',
                        '0',
                        '0',
                        '0',
                        '0',
                        $missingHeld,
                        $missingUsed,
                    ),
                    'kind' => 'settle',
                    'pool_id' => null,
                    'grant_id' => null,
                    'binding_window_id' => $winId,
                    'consent_window_id' => null,
                    'delta_held' => '0',
                    'delta_used' => '0',
                    'delta_expired' => '0',
                    'cap_held_delta' => '0',
                    'cap_used_delta' => '0',
                    'limit_held_delta' => $missingHeld,
                    'limit_used_delta' => $missingUsed,
                ];
            }
        }

        $releasedIncluded = MinorUnits::max('0', bcsub($heldIncluded, $split['included'], 0));
        $releasedBillable = MinorUnits::max('0', bcsub($heldBillable, $split['billable'], 0));
        $releasedTotal = bcadd($releasedIncluded, $releasedBillable, 0);

        $outbox = $split['billable'] === '0' ? null : [
            'window_id' => Ref::normalizeId($snapshot['commercial_window_id'] ?? $snapshot['windows'][0]['id']),
            'period_ref' => $snapshot['period_ref'],
            'quantity' => $split['billable'],
            'export_revision' => '1',
        ];

        $effectivePlan = [
            'settlement_version' => $actualVersion,
            'reservation_id' => $reservationId,
            'period_ref' => $snapshot['period_ref'],
            'included' => $split['included'],
            'billable' => $split['billable'],
            'unresolved' => $split['unresolved'],
            'released_included' => $releasedIncluded,
            'released_billable' => $releasedBillable,
            'released_total' => $releasedTotal,
            'allocations' => $allocations,
            'movements' => $movements,
            'outbox' => $outbox,
        ];

        return [
            'ok' => true,
            'reason' => $split['reason'],
            'settlement_version' => $actualVersion,
            'expected_settlement_version' => $expectedSettlementVersion,
            'reservation_id' => $reservationId,
            'state_version' => $reservation['state_version'],
            'fence' => $reservation['fence'],
            'period_ref' => $snapshot['period_ref'],
            'quantity' => $parsedQuantity,
            'included' => $split['included'],
            'billable' => $split['billable'],
            'unresolved' => $split['unresolved'],
            'released_included' => $releasedIncluded,
            'released_billable' => $releasedBillable,
            'released_total' => $releasedTotal,
            'export_quantity' => $split['export_quantity'],
            'new_billable_lines' => $split['new_billable_lines'],
            'allocations' => $allocations,
            'movements' => $movements,
            'outbox' => $outbox,
            'retained_previous_plan' => false,
            'effective_plan' => $effectivePlan,
        ];
    }

    /**
     * Match planned settle movements against persisted trf_movements rows by canonical key.
     *
     * @param  list<PlannedMovement>  $plannedMovements
     * @param  list<array<string, mixed>|stdClass>  $persistedMovements
     * @return array{
     *     matched: bool,
     *     planned_count: int,
     *     persisted_count: int,
     *     missing_in_persisted: list<string>,
     *     unexpected_in_persisted: list<string>
     * }
     */
    public static function matchMovements(array $plannedMovements, array $persistedMovements): array
    {
        $plannedKeys = [];
        foreach ($plannedMovements as $m) {
            $plannedKeys[] = $m['match_key'];
        }
        sort($plannedKeys, SORT_STRING);

        $persistedKeys = [];
        foreach ($persistedMovements as $row) {
            $r = is_array($row) ? $row : (array) $row;
            $persistedKeys[] = self::movementMatchKey(
                self::str($r['kind'] ?? ''),
                self::nullableStr($r['pool_id'] ?? null),
                self::nullableStr($r['grant_id'] ?? null),
                self::nullableStr($r['binding_window_id'] ?? null),
                self::nullableStr($r['consent_window_id'] ?? null),
                self::str($r['delta_held'] ?? '0'),
                self::str($r['delta_used'] ?? '0'),
                self::str($r['delta_expired'] ?? '0'),
                self::str($r['cap_held_delta'] ?? '0'),
                self::str($r['cap_used_delta'] ?? '0'),
                self::str($r['limit_held_delta'] ?? '0'),
                self::str($r['limit_used_delta'] ?? '0'),
            );
        }
        sort($persistedKeys, SORT_STRING);

        $missing = [];
        $unexpected = [];
        $plannedCounts = array_count_values($plannedKeys);
        $persistedCounts = array_count_values($persistedKeys);
        $allKeys = array_unique([...array_keys($plannedCounts), ...array_keys($persistedCounts)]);
        sort($allKeys, SORT_STRING);
        foreach ($allKeys as $key) {
            $pCount = $plannedCounts[$key] ?? 0;
            $sCount = $persistedCounts[$key] ?? 0;
            for ($i = 0; $i < $pCount - $sCount; $i++) {
                $missing[] = $key;
            }
            for ($i = 0; $i < $sCount - $pCount; $i++) {
                $unexpected[] = $key;
            }
        }

        return [
            'matched' => $missing === [] && $unexpected === [],
            'planned_count' => count($plannedKeys),
            'persisted_count' => count($persistedKeys),
            'missing_in_persisted' => $missing,
            'unexpected_in_persisted' => $unexpected,
        ];
    }

    public static function movementMatchKey(
        string $kind,
        ?string $poolId,
        ?string $grantId,
        ?string $bindingWindowId,
        ?string $consentWindowId,
        string $deltaHeld,
        string $deltaUsed,
        string $deltaExpired,
        string $capHeldDelta,
        string $capUsedDelta,
        string $limitHeldDelta,
        string $limitUsedDelta,
    ): string {
        return CanonicalJson::encode([
            'kind' => $kind,
            'pool_id' => Ref::normalizeId($poolId),
            'grant_id' => Ref::normalizeId($grantId),
            'binding_window_id' => Ref::normalizeId($bindingWindowId),
            'consent_window_id' => Ref::normalizeId($consentWindowId),
            'delta_held' => $deltaHeld,
            'delta_used' => $deltaUsed,
            'delta_expired' => $deltaExpired,
            'cap_held_delta' => $capHeldDelta,
            'cap_used_delta' => $capUsedDelta,
            'limit_held_delta' => $limitHeldDelta,
            'limit_used_delta' => $limitUsedDelta,
        ]);
    }

    /**
     * @param  ReservationPartSnapshot|stdClass  $part
     * @return array{
     *     id: string,
     *     pool_id: ?string,
     *     grant_id: ?string,
     *     binding_window_id: ?string,
     *     consent_window_id: ?string,
     *     included_max: numeric-string,
     *     billable_max: numeric-string,
     *     grant_expires_at: ?string,
     *     grant_voided_at: ?string
     * }
     */
    private static function normalizePart(array|stdClass $part): array
    {
        $row = is_array($part) ? $part : (array) $part;

        return [
            'id' => Ref::normalizeId(self::str($row['id'] ?? '')),
            'pool_id' => Ref::normalizeId(self::nullableStr($row['pool_id'] ?? null)),
            'grant_id' => Ref::normalizeId(self::nullableStr($row['grant_id'] ?? null)),
            'binding_window_id' => Ref::normalizeId(self::nullableStr($row['binding_window_id'] ?? null)),
            'consent_window_id' => Ref::normalizeId(self::nullableStr($row['consent_window_id'] ?? null)),
            'included_max' => MinorUnits::validate(self::str($row['included_max'] ?? '0')),
            'billable_max' => MinorUnits::validate(self::str($row['billable_max'] ?? '0')),
            'grant_expires_at' => self::nullableStamp($row['grant_expires_at'] ?? null),
            'grant_voided_at' => self::nullableStamp($row['grant_voided_at'] ?? null),
        ];
    }

    private static function grantClosed(?string $expiresAt, ?string $voidedAt, DateTimeImmutable $at): bool
    {
        $exp = self::parseInstant($expiresAt);
        $void = self::parseInstant($voidedAt);

        return ($exp instanceof DateTimeImmutable && $exp <= $at)
            || ($void instanceof DateTimeImmutable && $void <= $at);
    }

    private static function str(mixed $value): string
    {
        if (is_string($value)) {
            return $value;
        }
        if (is_int($value) || is_float($value)) {
            return (string) $value;
        }

        throw new InvalidArgumentException('Expected scalar string value.');
    }

    private static function nullableStr(mixed $value): ?string
    {
        return $value === null ? null : self::str($value);
    }

    private static function nullableStamp(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }
        if ($value instanceof DateTimeImmutable) {
            return CatalogStore::timestamp($value);
        }
        $raw = self::str($value);
        if ($raw === '') {
            return '';
        }
        try {
            return CatalogStore::timestamp(new DateTimeImmutable($raw));
        } catch (DateMalformedStringException) {
            return $raw;
        }
    }

    /** @return numeric-string|null */
    private static function parseQuantity(string $value): ?string
    {
        try {
            return MinorUnits::validate($value);
        } catch (InvalidArgumentException) {
            return null;
        }
    }

    private static function parseInstant(DateTimeImmutable|string|null $value): DateTimeImmutable|false|null
    {
        if ($value === null || $value instanceof DateTimeImmutable) {
            return $value;
        }
        if ($value === '') {
            return false;
        }
        try {
            return new DateTimeImmutable($value);
        } catch (DateMalformedStringException) {
            return false;
        }
    }
}
