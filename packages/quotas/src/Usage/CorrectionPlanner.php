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
use Tariffler\Quotas\Funding\MinorUnits;
use Tariffler\Quotas\Storage\LockOrder;

/**
 * Pure, lock-free correction split, version-guard, and movement planner.
 *
 * Operates strictly on explicit immutable values with canonical numeric(38,0) bcmath
 * arithmetic. Performs no SQL, acquires no locks, boots no framework services, and
 * never mutates input arrays or a supplied previous plan.
 *
 * @phpstan-type HeadRevisionSnapshot array{
 *     id: string,
 *     revision: int,
 *     digest: string,
 *     work_ref: ?string,
 *     attempt_ref: ?string,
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
 *     original_basis_ref?: ?string,
 *     payer_ref?: ?string,
 *     consent_window_limit?: ?string,
 *     windows: list<WindowSnapshot>,
 *     binding_windows?: list<string>
 * }
 * @phpstan-type CorrectionPartSnapshot array{
 *     id: ?string,
 *     pool_id: ?string,
 *     grant_id: ?string,
 *     binding_window_id: ?string,
 *     consent_window_id: ?string,
 *     included_max: string,
 *     billable_max: string,
 *     pool_granted?: ?string,
 *     pool_mode?: ?string,
 *     pool_held?: ?string,
 *     pool_used?: ?string,
 *     grant_free?: ?string,
 *     grant_expires_at?: ?string,
 *     grant_voided_at?: ?string,
 *     consent_cap_minor?: ?string,
 *     consent_held?: ?string,
 *     consent_used?: ?string
 * }
 * @phpstan-type BindingLimitSnapshot array{
 *     limit_minor: string,
 *     held: string,
 *     used: string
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
 *     kind: 'correct',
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
 *     payer_ref: ?string,
 *     original_basis_ref: ?string,
 *     quantity: numeric-string,
 *     billable_delta: numeric-string,
 *     explicit_zero: bool
 * }
 * @phpstan-type CorrectionPlan array{
 *     ok: bool,
 *     reason: ?string,
 *     correction_version: string,
 *     expected_correction_version: ?string,
 *     head_revision_id: string,
 *     head_revision: int,
 *     head_digest: string,
 *     revision: int,
 *     period_ref: string,
 *     payer_ref: ?string,
 *     original_basis_ref: ?string,
 *     quantity: string,
 *     included: numeric-string,
 *     billable: numeric-string,
 *     unresolved: numeric-string,
 *     billable_delta: numeric-string,
 *     restored_included: numeric-string,
 *     export_quantity: ?numeric-string,
 *     new_billable_lines: int,
 *     allocations: list<PlannedAllocation>,
 *     movements: list<PlannedMovement>,
 *     outbox: ?PlannedOutbox,
 *     retained_previous_plan: bool,
 *     effective_plan: ?array<string, mixed>
 * }
 */
final class CorrectionPlanner
{
    private const string NUMERIC_MAX = '99999999999999999999999999999999999999';

    /**
     * Compute a deterministic canonical version digest of the current head revision and its allocations.
     *
     * @param  list<CorrectionPartSnapshot|stdClass>  $parts
     * @param  array<string, string>  $prior
     */
    public static function correctionVersion(
        string $headRevisionId,
        int $headRevision,
        string $headDigest,
        string $snapshotId,
        array $parts,
        array $prior,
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
        $normalizedPrior = self::normalizePrior($prior);

        return CanonicalJson::commandDigest([
            'head_revision_id' => Ref::normalizeId($headRevisionId),
            'head_revision' => $headRevision,
            'head_digest' => $headDigest,
            'snapshot_id' => Ref::normalizeId($snapshotId),
            'parts' => $normalizedParts,
            'prior' => (object) $normalizedPrior,
        ]);
    }

    /**
     * Plan correction allocations, deltas, movements, and outbox effect without DB access or locks.
     *
     * On any conflict, non-final fact, predecessor mismatch, or version conflict, returns
     * zero allocations, zero movements, null outbox, and retains $previousPlan unchanged.
     *
     * @param  HeadRevisionSnapshot  $head
     * @param  DecisionSnapshot  $snapshot
     * @param  list<CorrectionPartSnapshot|stdClass>  $parts
     * @param  array<string, string>  $prior
     * @param  array<string, BindingLimitSnapshot>  $bindingLimits
     * @param  array<string, mixed>|null  $previousPlan
     * @return CorrectionPlan
     */
    public static function plan(
        string $quantity,
        int $revision,
        bool $final,
        ?string $predecessorDigest,
        ?string $workRef,
        ?string $attempt,
        string $meterId,
        string $unit,
        DateTimeImmutable|string $factFrom,
        DateTimeImmutable|string $factUntil,
        DateTimeImmutable|string $recordedAt,
        array $head,
        array $snapshot,
        array $parts,
        array $prior,
        array $bindingLimits = [],
        ?string $expectedCorrectionVersion = null,
        ?int $expectedHeadRevision = null,
        ?string $expectedHeadDigest = null,
        ?array $previousPlan = null,
        ?string $factSnapshotId = null,
    ): array {
        $headRevisionId = Ref::normalizeId($head['id']);
        $snapshotId = Ref::normalizeId($snapshot['id']);
        $headSnapshotId = Ref::normalizeId($head['snapshot_id']);
        $normalizedMeterId = Ref::normalizeId($meterId);
        $snapshotMeterId = Ref::normalizeId($snapshot['meter_id']);
        $normalizedFactSnapshotId = Ref::normalizeId($factSnapshotId);

        $normalizedParts = array_map(static fn (array|stdClass $part): array => self::normalizePart($part), $parts);
        $normalizedPrior = self::normalizePrior($prior);
        $actualVersion = self::correctionVersion(
            $headRevisionId,
            $head['revision'],
            $head['digest'],
            $headSnapshotId,
            $normalizedParts,
            $normalizedPrior,
        );

        $payerRef = $snapshot['payer_ref'] ?? null;
        $originalBasisRef = $snapshot['original_basis_ref'] ?? null;

        $reject = static fn (string $reason): array => [
            'ok' => false,
            'reason' => $reason,
            'correction_version' => $actualVersion,
            'expected_correction_version' => $expectedCorrectionVersion,
            'head_revision_id' => $headRevisionId,
            'head_revision' => $head['revision'],
            'head_digest' => $head['digest'],
            'revision' => $revision,
            'period_ref' => $snapshot['period_ref'],
            'payer_ref' => $payerRef,
            'original_basis_ref' => $originalBasisRef,
            'quantity' => $quantity,
            'included' => '0',
            'billable' => '0',
            'unresolved' => '0',
            'billable_delta' => '0',
            'restored_included' => '0',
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
        $at = self::parseInstant($recordedAt);
        if (! $from instanceof DateTimeImmutable || ! $until instanceof DateTimeImmutable || ! $at instanceof DateTimeImmutable || $from >= $until) {
            return $reject('conflict');
        }

        if ($workRef !== $head['work_ref']
            || $attempt !== $head['attempt_ref']
            || $normalizedMeterId !== $snapshotMeterId
            || $unit !== $snapshot['unit']
            || $headSnapshotId !== $snapshotId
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

        if ($expectedHeadRevision !== null && $expectedHeadRevision !== $head['revision']) {
            return $reject('version_conflict');
        }
        if ($expectedHeadDigest !== null && ! hash_equals($expectedHeadDigest, $head['digest'])) {
            return $reject('version_conflict');
        }
        if ($expectedCorrectionVersion !== null && ! hash_equals($expectedCorrectionVersion, $actualVersion)) {
            return $reject('version_conflict');
        }

        if ($revision - 1 !== $head['revision']) {
            return $reject('predecessor_expected');
        }
        if (! hash_equals($head['digest'], $predecessorDigest ?? '')) {
            return $reject('conflict');
        }

        $bindingWindowIds = LockOrder::sortIds(array_merge(
            array_map(static fn (string $id): string => Ref::normalizeId($id), $snapshot['binding_windows'] ?? []),
            array_values(array_filter(array_column($normalizedParts, 'binding_window_id'), 'is_string')),
        ));

        /** @var array<string, numeric-string> $bindingFree */
        $bindingFree = [];
        $normalizedBindingLimits = [];
        foreach ($bindingLimits as $winId => $limit) {
            $normalizedBindingLimits[Ref::normalizeId($winId)] = $limit;
        }
        foreach ($bindingWindowIds as $winId) {
            if (isset($normalizedBindingLimits[$winId])) {
                $limit = $normalizedBindingLimits[$winId];
                $bindingFree[$winId] = MinorUnits::max(
                    '0',
                    bcsub(
                        bcsub(MinorUnits::validate($limit['limit_minor']), MinorUnits::validate($limit['held']), 0),
                        MinorUnits::validate($limit['used']),
                        0,
                    ),
                );
            }
        }

        $consentWindowLimit = isset($snapshot['consent_window_limit'])
            ? self::parseQuantity($snapshot['consent_window_limit'])
            : null;

        /** @var list<array{part: array{id: ?string, pool_id: ?string, grant_id: ?string, binding_window_id: ?string, consent_window_id: ?string, included_max: numeric-string, billable_max: numeric-string, pool_granted: ?numeric-string, pool_mode: ?string, pool_held: numeric-string, pool_used: numeric-string, grant_free: ?numeric-string, grant_expires_at: ?string, grant_voided_at: ?string, consent_cap_minor: numeric-string, consent_held: numeric-string, consent_used: numeric-string}, key: string, kind: AllocationKind::Included|AllocationKind::Billable, previous: numeric-string, free: numeric-string}> $slices */
        $slices = [];
        /** @var array{included: array{previous: numeric-string, free: numeric-string}, billable: array{previous: numeric-string, free: numeric-string}} $totals */
        $totals = ['included' => ['previous' => '0', 'free' => '0'], 'billable' => ['previous' => '0', 'free' => '0']];

        foreach ($normalizedParts as $part) {
            $key = $part['id'] ?? 'record';
            $previous = $normalizedPrior[$key] ?? '0';
            $isIncluded = $part['pool_id'] !== null;
            $kind = $isIncluded ? AllocationKind::Included : AllocationKind::Billable;
            $max = $isIncluded ? $part['included_max'] : $part['billable_max'];
            $headroom = MinorUnits::max('0', bcsub($max, $previous, 0));

            if ($isIncluded) {
                $free = match (true) {
                    $part['pool_granted'] === null => bcsub(self::NUMERIC_MAX, $part['pool_used'], 0),
                    $part['pool_mode'] === 'capacity' => MinorUnits::max(
                        '0',
                        bcsub($part['pool_granted'], bcadd($part['pool_held'], $part['pool_used'], 0), 0),
                    ),
                    $part['grant_id'] !== null && ! self::grantClosed($part['grant_expires_at'], $part['grant_voided_at'], $at) => $part['grant_free'] ?? '0',
                    default => '0',
                };
                $free = MinorUnits::min($free, $headroom);
                $applicableWindows = $bindingWindowIds !== []
                    ? $bindingWindowIds
                    : ($part['binding_window_id'] === null ? [] : [$part['binding_window_id']]);
                foreach ($applicableWindows as $winId) {
                    if (isset($bindingFree[$winId])) {
                        $free = MinorUnits::min($free, $bindingFree[$winId]);
                    }
                }
                foreach ($applicableWindows as $winId) {
                    if (isset($bindingFree[$winId])) {
                        $bindingFree[$winId] = bcsub($bindingFree[$winId], $free, 0);
                    }
                }
            } else {
                $limit = $consentWindowLimit !== null
                    ? MinorUnits::min($part['consent_cap_minor'], $consentWindowLimit)
                    : $part['consent_cap_minor'];
                $free = MinorUnits::max(
                    '0',
                    bcsub(bcsub($limit, $part['consent_held'], 0), $part['consent_used'], 0),
                );
                $free = MinorUnits::min($free, $headroom);
            }

            $slices[] = [
                'part' => $part,
                'key' => $key,
                'kind' => $kind,
                'previous' => $previous,
                'free' => $free,
            ];
            $kindKey = $kind->value;
            $totals[$kindKey]['previous'] = bcadd($totals[$kindKey]['previous'], $previous, 0);
            $totals[$kindKey]['free'] = bcadd($totals[$kindKey]['free'], $free, 0);
        }

        $split = (new AllocateUsage)->allocate(
            $parsedQuantity,
            $includedMax,
            $billableMax,
            $totals['included']['previous'],
            $totals['billable']['previous'],
            $totals['included']['free'],
            $totals['billable']['free'],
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

        $keep = [
            'included' => MinorUnits::min($totals['included']['previous'], $split['included']),
            'billable' => MinorUnits::min($totals['billable']['previous'], $split['billable']),
        ];
        $add = [
            'included' => bcsub($split['included'], $keep['included'], 0),
            'billable' => bcsub($split['billable'], $keep['billable'], 0),
        ];

        /** @var numeric-string $totalUsedDelta */
        $totalUsedDelta = '0';
        /** @var array<string, numeric-string> $partsUsedByWindow */
        $partsUsedByWindow = [];
        $movements = [];

        foreach ($slices as $slice) {
            $part = $slice['part'];
            $sliceKind = $slice['kind']->value;
            $kept = MinorUnits::min($keep[$sliceKind], $slice['previous']);
            $added = MinorUnits::min($add[$sliceKind], $slice['free']);
            $keep[$sliceKind] = bcsub($keep[$sliceKind], $kept, 0);
            $add[$sliceKind] = bcsub($add[$sliceKind], $added, 0);
            $sliceQty = bcadd($kept, $added, 0);
            $isIncluded = $slice['kind'] === AllocationKind::Included;

            if ($sliceQty !== '0') {
                $allocations[] = [
                    'slice_key' => $slice['key'],
                    'kind' => $slice['kind'],
                    'quantity' => $sliceQty,
                    'reason' => null,
                    'reservation_part_id' => $part['id'],
                    'pool_id' => $part['pool_id'],
                    'grant_id' => $part['grant_id'],
                    'binding_window_id' => $part['binding_window_id'],
                    'consent_window_id' => $part['consent_window_id'],
                ];
            }

            $used = bcsub($sliceQty, $slice['previous'], 0);
            if ($used === '0') {
                continue;
            }

            if ($isIncluded) {
                $totalUsedDelta = bcadd($totalUsedDelta, $used, 0);
                if ($part['binding_window_id'] !== null) {
                    $partsUsedByWindow[$part['binding_window_id']] = bcadd(
                        $partsUsedByWindow[$part['binding_window_id']] ?? '0',
                        $used,
                        0,
                    );
                }
            }

            $expired = self::grantClosed($part['grant_expires_at'], $part['grant_voided_at'], $at)
                ? MinorUnits::max('0', bcsub('0', $used, 0))
                : '0';

            $deltaUsed = $isIncluded ? $used : '0';
            $capUsedDelta = $isIncluded ? '0' : $used;
            $limitUsedDelta = $part['binding_window_id'] === null ? '0' : $deltaUsed;

            $movements[] = [
                'match_key' => SettlePlanner::movementMatchKey(
                    'correct',
                    $part['pool_id'],
                    $part['grant_id'],
                    $part['binding_window_id'],
                    $part['consent_window_id'],
                    '0',
                    $deltaUsed,
                    $expired,
                    '0',
                    $capUsedDelta,
                    '0',
                    $limitUsedDelta,
                ),
                'kind' => 'correct',
                'pool_id' => $part['pool_id'],
                'grant_id' => $part['grant_id'],
                'binding_window_id' => $part['binding_window_id'],
                'consent_window_id' => $part['consent_window_id'],
                'delta_held' => '0',
                'delta_used' => $deltaUsed,
                'delta_expired' => $expired,
                'cap_held_delta' => '0',
                'cap_used_delta' => $capUsedDelta,
                'limit_held_delta' => '0',
                'limit_used_delta' => $limitUsedDelta,
            ];
        }

        if ($bindingWindowIds !== [] && $totalUsedDelta !== '0') {
            foreach ($bindingWindowIds as $winId) {
                $missingUsed = bcsub($totalUsedDelta, $partsUsedByWindow[$winId] ?? '0', 0);
                if ($missingUsed === '0') {
                    continue;
                }
                $movements[] = [
                    'match_key' => SettlePlanner::movementMatchKey(
                        'correct',
                        null,
                        null,
                        $winId,
                        null,
                        '0',
                        '0',
                        '0',
                        '0',
                        '0',
                        '0',
                        $missingUsed,
                    ),
                    'kind' => 'correct',
                    'pool_id' => null,
                    'grant_id' => null,
                    'binding_window_id' => $winId,
                    'consent_window_id' => null,
                    'delta_held' => '0',
                    'delta_used' => '0',
                    'delta_expired' => '0',
                    'cap_held_delta' => '0',
                    'cap_used_delta' => '0',
                    'limit_held_delta' => '0',
                    'limit_used_delta' => $missingUsed,
                ];
            }
        }

        $restoredIncluded = MinorUnits::max('0', bcsub($totals['included']['previous'], $split['included'], 0));

        $outbox = $split['billable'] === $totals['billable']['previous'] ? null : [
            'window_id' => Ref::normalizeId($snapshot['commercial_window_id'] ?? $snapshot['windows'][0]['id']),
            'period_ref' => $snapshot['period_ref'],
            'payer_ref' => $payerRef,
            'original_basis_ref' => $originalBasisRef,
            'quantity' => $split['billable'],
            'billable_delta' => $split['billable_delta'],
            'explicit_zero' => $split['billable'] === '0',
        ];

        $effectivePlan = [
            'correction_version' => $actualVersion,
            'head_revision_id' => $headRevisionId,
            'head_revision' => $head['revision'],
            'revision' => $revision,
            'period_ref' => $snapshot['period_ref'],
            'payer_ref' => $payerRef,
            'original_basis_ref' => $originalBasisRef,
            'included' => $split['included'],
            'billable' => $split['billable'],
            'unresolved' => $split['unresolved'],
            'billable_delta' => $split['billable_delta'],
            'restored_included' => $restoredIncluded,
            'allocations' => $allocations,
            'movements' => $movements,
            'outbox' => $outbox,
        ];

        return [
            'ok' => true,
            'reason' => $split['reason'],
            'correction_version' => $actualVersion,
            'expected_correction_version' => $expectedCorrectionVersion,
            'head_revision_id' => $headRevisionId,
            'head_revision' => $head['revision'],
            'head_digest' => $head['digest'],
            'revision' => $revision,
            'period_ref' => $snapshot['period_ref'],
            'payer_ref' => $payerRef,
            'original_basis_ref' => $originalBasisRef,
            'quantity' => $parsedQuantity,
            'included' => $split['included'],
            'billable' => $split['billable'],
            'unresolved' => $split['unresolved'],
            'billable_delta' => $split['billable_delta'],
            'restored_included' => $restoredIncluded,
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
     * Match planned correction movements against persisted trf_movements rows by canonical key.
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
            $persistedKeys[] = SettlePlanner::movementMatchKey(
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

    /**
     * @param  CorrectionPartSnapshot|stdClass  $part
     * @return array{
     *     id: ?string,
     *     pool_id: ?string,
     *     grant_id: ?string,
     *     binding_window_id: ?string,
     *     consent_window_id: ?string,
     *     included_max: numeric-string,
     *     billable_max: numeric-string,
     *     pool_granted: ?numeric-string,
     *     pool_mode: ?string,
     *     pool_held: numeric-string,
     *     pool_used: numeric-string,
     *     grant_free: ?numeric-string,
     *     grant_expires_at: ?string,
     *     grant_voided_at: ?string,
     *     consent_cap_minor: numeric-string,
     *     consent_held: numeric-string,
     *     consent_used: numeric-string
     * }
     */
    private static function normalizePart(array|stdClass $part): array
    {
        $row = is_array($part) ? $part : (array) $part;
        $poolGrantedRaw = self::nullableStr($row['pool_granted'] ?? null);
        $grantFreeRaw = self::nullableStr($row['grant_free'] ?? null);

        return [
            'id' => Ref::normalizeId(self::nullableStr($row['id'] ?? null)),
            'pool_id' => Ref::normalizeId(self::nullableStr($row['pool_id'] ?? null)),
            'grant_id' => Ref::normalizeId(self::nullableStr($row['grant_id'] ?? null)),
            'binding_window_id' => Ref::normalizeId(self::nullableStr($row['binding_window_id'] ?? null)),
            'consent_window_id' => Ref::normalizeId(self::nullableStr($row['consent_window_id'] ?? null)),
            'included_max' => MinorUnits::validate(self::str($row['included_max'] ?? '0')),
            'billable_max' => MinorUnits::validate(self::str($row['billable_max'] ?? '0')),
            'pool_granted' => $poolGrantedRaw === null ? null : MinorUnits::validate($poolGrantedRaw),
            'pool_mode' => self::nullableStr($row['pool_mode'] ?? null),
            'pool_held' => MinorUnits::validate(self::str($row['pool_held'] ?? '0')),
            'pool_used' => MinorUnits::validate(self::str($row['pool_used'] ?? '0')),
            'grant_free' => $grantFreeRaw === null ? null : MinorUnits::validate($grantFreeRaw),
            'grant_expires_at' => self::nullableStamp($row['grant_expires_at'] ?? null),
            'grant_voided_at' => self::nullableStamp($row['grant_voided_at'] ?? null),
            'consent_cap_minor' => MinorUnits::validate(self::str($row['consent_cap_minor'] ?? '0')),
            'consent_held' => MinorUnits::validate(self::str($row['consent_held'] ?? '0')),
            'consent_used' => MinorUnits::validate(self::str($row['consent_used'] ?? '0')),
        ];
    }

    /**
     * @param  array<string, string>  $prior
     * @return array<string, numeric-string>
     */
    private static function normalizePrior(array $prior): array
    {
        $normalized = [];
        foreach ($prior as $sliceKey => $qty) {
            $normalized[Ref::normalizeId($sliceKey)] = MinorUnits::validate($qty);
        }
        ksort($normalized, SORT_STRING);

        return $normalized;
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
