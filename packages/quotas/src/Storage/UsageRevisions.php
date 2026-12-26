<?php

declare(strict_types=1);

namespace Tariffler\Quotas\Storage;

use DateTimeImmutable;
use Illuminate\Database\PostgresConnection;
use Illuminate\Database\Query\Builder;
use LogicException;
use stdClass;
use Tariffler\Core\Catalog\CatalogRejection;
use Tariffler\Core\Data\CanonicalJson;
use Tariffler\Core\Data\CommandEffect;
use Tariffler\Core\Data\Ref;
use Tariffler\Core\Enums\CommandResultCode;
use Tariffler\Core\Storage\CatalogStore;
use Tariffler\Core\Storage\CommandJournal;
use Tariffler\Core\Storage\RefKey;
use Tariffler\Quotas\Data\UsageFact;
use Tariffler\Quotas\Enums\AllocationKind;
use Tariffler\Quotas\Funding\MinorUnits;
use Tariffler\Quotas\Meters\StorageGauge;
use Tariffler\Quotas\Usage\AllocateUsage;
use Tariffler\Quotas\Usage\CorrectionPlanner;
use Tariffler\Quotas\Usage\SettlePlanner;

/**
 * @internal
 *
 * @phpstan-import-type Reservation from UsageStore
 * @phpstan-import-type Snapshot from UsageStore
 * @phpstan-import-type StoredPart from UsageStore
 * @phpstan-import-type LockedParts from UsageStore
 *
 * @phpstan-type Revision stdClass&object{id: string, source_ref: string, fact_id: string, revision: int,
 *     reservation_id: ?string, snapshot_id: string, work_ref: ?string, attempt_ref: ?string, meter_id: string,
 *     unit: string, quantity: numeric-string, digest: string, evidence_ref: string, result_body: string}
 * @phpstan-type AllocationRow stdClass&object{id: string, usage_revision_id: string, slice_key: string, kind: string,
 *     quantity: numeric-string, reason: ?string, basis_ref: ?string, payer_ref: ?string}
 * @phpstan-type Slice array{part: StoredPart, key: string, kind: AllocationKind::Included|AllocationKind::Billable,
 *     held: numeric-string, previous: numeric-string, free: numeric-string}
 */
final readonly class UsageRevisions
{
    private const string NUMERIC_MAX = '99999999999999999999999999999999999999';

    public function __construct(private UsageStore $store, private AllocateUsage $allocate) {}

    public function chain(PostgresConnection $db, string $space, Ref $source, string $fact): Builder
    {
        return $this->store->table($db, 'trf_usage_revisions', $space)->where('source_ref', $source->key())->where('fact_id', $fact);
    }

    /** @return Revision|null */
    public function revision(PostgresConnection $db, string $space, Ref $source, string $fact, ?int $revision = null): ?stdClass
    {
        $chain = $this->chain($db, $space, $source, $fact);
        if ($revision !== null) {
            $chain->where('revision', $revision);
        }

        /** @var Revision|null */
        return $chain->orderByDesc('revision')->first();
    }

    /** @param Revision $revision */
    public function isGaugeRevision(PostgresConnection $db, string $space, Ref $source, stdClass $revision): bool
    {
        // The command receipt is committed with the derived revision and identifies its producer.
        return str_starts_with($revision->fact_id, UsageFact::GAUGE_PREFIX)
            && RefKey::where($this->store->table($db, 'trf_commands', $space), 'source_key', $source, legacy: false)
                ->where([
                    'command_kind' => StorageGauge::AGGREGATE, 'result_code' => CommandResultCode::Succeeded->value,
                    'result_ref' => $revision->id,
                ])->exists();
    }

    /** @return Revision|null */
    public function byId(PostgresConnection $db, string $space, string $id): ?stdClass
    {
        /** @var Revision|null */
        return $this->store->table($db, 'trf_usage_revisions', $space)->where('id', $id)->first();
    }

    /** @return AllocationRow|null */
    public function allocation(PostgresConnection $db, string $space, string $id): ?stdClass
    {
        /** @var AllocationRow|null */
        return $this->store->table($db, 'trf_usage_allocations', $space)->where('id', $id)->first();
    }

    /**
     * @param  Snapshot  $snapshot
     * @param  array<string, mixed>  $approval
     */
    public static function digest(UsageFact $fact, stdClass $snapshot, ?Ref $reason = null, array $approval = []): string
    {
        return CanonicalJson::commandDigest([
            'fact' => ['snapshot_id' => $snapshot->id] + $fact->input(), 'space_id' => $snapshot->space_id,
            'reason' => $reason, 'approval' => (object) $approval,
        ]);
    }

    /** @param Revision $row */
    public static function replay(stdClass $row, string $digest): CommandEffect
    {
        if (! hash_equals($row->digest, $digest)) {
            return UsageStore::reject('conflict');
        }

        /** @var array<string, mixed> $body */
        $body = json_decode($row->result_body, true, flags: JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);

        return new CommandEffect(ref: $row->id, body: ['fact_replay' => true] + $body);
    }

    /** @param Snapshot $snapshot */
    public static function matchesSnapshot(UsageFact $fact, stdClass $snapshot): bool
    {
        if ($fact->meter !== $snapshot->meter->id || $fact->unit !== $snapshot->meter->unit
            || ($fact->snapshotId !== null && $fact->snapshotId !== $snapshot->id)) {
            return false;
        }
        foreach ($snapshot->windows as $window) {
            if ($fact->from < new DateTimeImmutable($window->starts_at) || $fact->until > new DateTimeImmutable($window->ends_at)) {
                return false;
            }
        }

        return $snapshot->windows !== [];
    }

    /**
     * The fact and window gates are already held. Persist a full revision and its deltas on the caller's transaction.
     *
     * @param  Snapshot  $snapshot
     * @param  list<StoredPart>  $parts
     * @param  Revision|null  $previous
     * @param  Reservation|null  $reservationRow
     */
    public function write(
        PostgresConnection $db, string $space, UsageFact $fact, stdClass $snapshot, string $digest, array $parts,
        ?string $reservation = null, ?stdClass $previous = null, ?Ref $reason = null,
        ?stdClass $reservationRow = null, ?string $expectedSettlementVersion = null,
        ?int $expectedStateVersion = null, ?int $expectedFence = null,
        ?string $expectedCorrectionVersion = null, ?int $expectedHeadRevision = null, ?string $expectedHeadDigest = null,
    ): CommandEffect {
        if ($snapshot->allocator_version !== '1') {
            throw new LogicException('Unsupported usage allocator version.');
        }
        $bindingWindowIds = LockOrder::sortIds(array_merge(
            UsageStore::snapshotBindingWindows($snapshot),
            array_values(array_filter(array_column($parts, 'binding_window_id'))),
        ));
        $resources = $this->store->lockParts($db, $space, $parts, $bindingWindowIds);
        $at = CommandJournal::now($db);
        /** @var array<string, numeric-string> $prior */
        $prior = $previous === null ? [] : $this->store->table($db, 'trf_usage_allocations', $space)
            ->where('usage_revision_id', $previous->id)->where('kind', '<>', AllocationKind::Unresolved->value)
            ->pluck('quantity', 'slice_key')->all();
        $settling = $reservation !== null && $previous === null;
        $settlePlan = null;
        $correctionPlan = null;
        if ($settling && $reservationRow !== null) {
            $plannerParts = [];
            foreach ($parts as $part) {
                $grant = $part->grant_id !== null ? ($resources['grants'][$part->grant_id] ?? null) : null;
                $plannerParts[] = [
                    'id' => $part->id ?? '',
                    'pool_id' => $part->pool_id,
                    'grant_id' => $part->grant_id,
                    'binding_window_id' => $part->binding_window_id,
                    'consent_window_id' => $part->consent_window_id,
                    'included_max' => $part->included_max,
                    'billable_max' => $part->billable_max,
                    'grant_expires_at' => $grant?->expires_at,
                    'grant_voided_at' => $grant?->voided_at,
                ];
            }
            $settlePlan = SettlePlanner::plan(
                $fact->quantity,
                $fact->final,
                $fact->workRef,
                $fact->attempt,
                $fact->meter,
                $fact->unit,
                $fact->from,
                $fact->until,
                $at,
                [
                    'id' => $reservationRow->id,
                    'work_ref' => $reservationRow->work_ref,
                    'state' => $reservationRow->state,
                    'state_version' => (int) $reservationRow->state_version,
                    'fence' => (int) $reservationRow->fence,
                    'dispatch_attempt' => $reservationRow->dispatch_attempt,
                    'snapshot_id' => $reservationRow->snapshot_id,
                ],
                [
                    'id' => $snapshot->id,
                    'meter_id' => $snapshot->meter->id,
                    'unit' => $snapshot->meter->unit,
                    'included_max' => $snapshot->included_max,
                    'billable_max' => $snapshot->billable_max,
                    'period_ref' => $snapshot->period_ref,
                    'commercial_window_id' => $snapshot->commercial_window_id ?? null,
                    'windows' => array_map(static fn (object $w): array => [
                        'id' => $w->id,
                        'starts_at' => $w->starts_at,
                        'ends_at' => $w->ends_at,
                    ], $snapshot->windows),
                    'binding_windows' => $bindingWindowIds,
                ],
                $plannerParts,
                expectedSettlementVersion: $expectedSettlementVersion,
                expectedStateVersion: $expectedStateVersion,
                expectedFence: $expectedFence,
                factSnapshotId: $fact->snapshotId,
            );
            if (! $settlePlan['ok']) {
                throw new CatalogRejection($settlePlan['reason'] ?? 'conflict');
            }
        }
        if ($previous !== null) {
            $consentSnapshot = $snapshot->consent ?? null;
            $plannerParts = [];
            foreach ($parts as $part) {
                $isIncluded = $part->pool_id !== null;
                $pool = $isIncluded ? $resources['pools'][$part->pool_id] : null;
                $grant = $part->grant_id !== null ? ($resources['grants'][$part->grant_id] ?? null) : null;
                $cap = ! $isIncluded && $part->consent_window_id !== null
                    ? ($resources['consents'][$part->consent_window_id] ?? null)
                    : null;
                $plannerParts[] = [
                    'id' => $part->id,
                    'pool_id' => $part->pool_id,
                    'grant_id' => $part->grant_id,
                    'binding_window_id' => $part->binding_window_id,
                    'consent_window_id' => $part->consent_window_id,
                    'included_max' => $part->included_max,
                    'billable_max' => $part->billable_max,
                    'pool_granted' => $pool?->granted,
                    'pool_mode' => $pool?->mode,
                    'pool_held' => $pool !== null ? $pool->held : '0',
                    'pool_used' => $pool !== null ? $pool->used : '0',
                    'grant_free' => $grant !== null ? QuotaStore::free($grant) : null,
                    'grant_expires_at' => $grant?->expires_at,
                    'grant_voided_at' => $grant?->voided_at,
                    'consent_cap_minor' => $cap !== null ? $cap->cap_minor : '0',
                    'consent_held' => $cap !== null ? $cap->held : '0',
                    'consent_used' => $cap !== null ? $cap->used : '0',
                ];
            }
            $bindingLimits = [];
            foreach ($bindingWindowIds as $winId) {
                if (isset($resources['bindings'][$winId])) {
                    $limit = $resources['bindings'][$winId];
                    $bindingLimits[$winId] = [
                        'limit_minor' => $limit->limit_minor,
                        'held' => $limit->held,
                        'used' => $limit->used,
                    ];
                }
            }
            $correctionPlan = CorrectionPlanner::plan(
                $fact->quantity,
                $fact->revision,
                $fact->final,
                $fact->predecessorDigest,
                $fact->workRef,
                $fact->attempt,
                $fact->meter,
                $fact->unit,
                $fact->from,
                $fact->until,
                $at,
                [
                    'id' => $previous->id,
                    'revision' => $previous->revision,
                    'digest' => $previous->digest,
                    'work_ref' => $previous->work_ref,
                    'attempt_ref' => $previous->attempt_ref,
                    'snapshot_id' => $previous->snapshot_id,
                ],
                [
                    'id' => $snapshot->id,
                    'meter_id' => $snapshot->meter->id,
                    'unit' => $snapshot->meter->unit,
                    'included_max' => $snapshot->included_max,
                    'billable_max' => $snapshot->billable_max,
                    'period_ref' => $snapshot->period_ref,
                    'commercial_window_id' => $snapshot->commercial_window_id ?? null,
                    'original_basis_ref' => $snapshot->original_basis_ref,
                    'payer_ref' => self::refKey($consentSnapshot?->payer_ref),
                    'consent_window_limit' => $snapshot->consent_window_limit ?? $consentSnapshot?->cap_minor,
                    'windows' => array_map(static fn (object $w): array => [
                        'id' => $w->id,
                        'starts_at' => $w->starts_at,
                        'ends_at' => $w->ends_at,
                    ], $snapshot->windows),
                    'binding_windows' => $bindingWindowIds,
                ],
                $plannerParts,
                $prior,
                $bindingLimits,
                expectedCorrectionVersion: $expectedCorrectionVersion,
                expectedHeadRevision: $expectedHeadRevision,
                expectedHeadDigest: $expectedHeadDigest,
                factSnapshotId: $fact->snapshotId,
            );
            if (! $correctionPlan['ok']) {
                throw new CatalogRejection($correctionPlan['reason'] ?? 'conflict');
            }
        }
        $slices = $this->slices($snapshot, $parts, $resources, $prior, $settling, $at, $bindingWindowIds);
        $totals = ['included' => ['previous' => '0', 'free' => '0'], 'billable' => ['previous' => '0', 'free' => '0']];
        foreach ($slices as $slice) {
            $kind = $slice['kind']->value;
            $totals[$kind]['previous'] = bcadd($totals[$kind]['previous'], $slice['previous'], 0);
            $totals[$kind]['free'] = bcadd($totals[$kind]['free'], $slice['free'], 0);
        }
        $split = $settlePlan !== null
            ? [
                'included' => $settlePlan['included'],
                'billable' => $settlePlan['billable'],
                'unresolved' => $settlePlan['unresolved'],
                'reason' => $settlePlan['reason'],
                'export_quantity' => $settlePlan['export_quantity'],
                'new_billable_lines' => $settlePlan['new_billable_lines'],
            ]
            : ($correctionPlan !== null
                ? [
                    'included' => $correctionPlan['included'],
                    'billable' => $correctionPlan['billable'],
                    'unresolved' => $correctionPlan['unresolved'],
                    'billable_delta' => $correctionPlan['billable_delta'],
                    'reason' => $correctionPlan['reason'],
                    'export_quantity' => $correctionPlan['export_quantity'],
                    'new_billable_lines' => $correctionPlan['new_billable_lines'],
                ]
                : $this->allocate->allocate($fact->quantity, $snapshot->included_max, $snapshot->billable_max,
                    $totals['included']['previous'], $totals['billable']['previous'], $totals['included']['free'], $totals['billable']['free']));
        $consent = $snapshot->consent ?? null;
        $paidBasis = self::refKey($consent?->overage_basis_ref);
        $payer = self::refKey($consent?->payer_ref);
        $includedBasis = self::refKey($snapshot->coverage->included_basis ?? null);
        $row = QuotaStore::row($space, []);
        $id = $row['id'];
        assert(is_string($id));
        $allocations = [];
        $unresolvedId = null;
        if ($split['unresolved'] !== '0') {
            $unresolved = QuotaStore::row($space, [
                'usage_revision_id' => $id, 'slice_key' => 'unresolved', 'kind' => AllocationKind::Unresolved->value,
                'quantity' => $split['unresolved'], 'basis_ref' => null, 'payer_ref' => null,
                'reservation_part_id' => null, 'pool_id' => null, 'grant_id' => null,
                'binding_window_id' => null, 'consent_window_id' => null, 'reason' => $split['reason'],
            ]);
            $allocations[] = $unresolved;
            $unresolvedId = $unresolved['id'];
        }
        $result = $split + [
            'digest' => $digest, 'fact_id' => $fact->factId, 'revision' => (string) $fact->revision, 'snapshot_id' => $snapshot->id,
            'original_basis_ref' => $snapshot->original_basis_ref, 'payer_ref' => $payer, 'period_ref' => $snapshot->period_ref,
            'commercial_mapping' => $snapshot->commercial_mapping ?? null, 'unresolved_allocation_id' => $unresolvedId,
        ];
        $db->table('trf_usage_revisions')->insert($row + [
            'source_ref' => $fact->source->key(), 'fact_id' => $fact->factId, 'revision' => $fact->revision,
            'predecessor_id' => $previous?->id, 'predecessor_digest' => $fact->predecessorDigest,
            'reservation_id' => $reservation, 'snapshot_id' => $snapshot->id, 'work_ref' => $fact->workRef, 'attempt_ref' => $fact->attempt,
            'meter_id' => $fact->meter, 'unit' => $fact->unit, 'quantity' => $fact->quantity,
            'physical_breakdown' => CanonicalJson::encodeCommandResult($fact->breakdown),
            'started_at' => CatalogStore::timestamp($fact->from), 'ended_at' => CatalogStore::timestamp($fact->until),
            'evidence_ref' => $fact->evidence->key(), 'reason_ref' => $reason?->key(), 'digest' => $digest,
            'result_body' => CanonicalJson::encodeCommandResult($result), 'recorded_at' => CatalogStore::timestamp($at),
        ]);

        // Preserve already-used original lots first. On decreases, release the tail in original depletion order.
        $keep = [
            'included' => MinorUnits::min($totals['included']['previous'], $split['included']),
            'billable' => MinorUnits::min($totals['billable']['previous'], $split['billable']),
        ];
        $add = ['included' => bcsub($split['included'], $keep['included'], 0), 'billable' => bcsub($split['billable'], $keep['billable'], 0)];
        $totalHeldDelta = '0';
        $totalUsedDelta = '0';
        $partsHeldByWindow = [];
        $partsUsedByWindow = [];
        $kind = $previous !== null ? 'correct' : ($settling ? 'settle' : 'record');
        foreach ($slices as $slice) {
            $part = $slice['part'];
            $sliceKind = $slice['kind']->value;
            $kept = MinorUnits::min($keep[$sliceKind], $slice['previous']);
            $added = MinorUnits::min($add[$sliceKind], $slice['free']);
            $keep[$sliceKind] = bcsub($keep[$sliceKind], $kept, 0);
            $add[$sliceKind] = bcsub($add[$sliceKind], $added, 0);
            $quantity = bcadd($kept, $added, 0);
            $isIncluded = $slice['kind'] === AllocationKind::Included;
            if ($quantity !== '0') {
                $allocations[] = QuotaStore::row($space, [
                    'usage_revision_id' => $id, 'slice_key' => $slice['key'], 'kind' => $sliceKind, 'quantity' => $quantity,
                    'basis_ref' => $isIncluded ? $includedBasis : $paidBasis, 'payer_ref' => $isIncluded ? null : $payer,
                    'reservation_part_id' => $part->id, 'pool_id' => $part->pool_id, 'grant_id' => $part->grant_id,
                    'binding_window_id' => $part->binding_window_id, 'consent_window_id' => $part->consent_window_id,
                    'reason' => null,
                ]);
            }
            $used = bcsub($quantity, $slice['previous'], 0);
            if ($used === '0' && $slice['held'] === '0') {
                continue;
            }
            $held = bcsub('0', $slice['held'], 0);
            if ($isIncluded) {
                $totalHeldDelta = bcadd($totalHeldDelta, $held, 0);
                $totalUsedDelta = bcadd($totalUsedDelta, $used, 0);
                if ($part->binding_window_id !== null) {
                    $partsHeldByWindow[$part->binding_window_id] = bcadd($partsHeldByWindow[$part->binding_window_id] ?? '0', $held, 0);
                    $partsUsedByWindow[$part->binding_window_id] = bcadd($partsUsedByWindow[$part->binding_window_id] ?? '0', $used, 0);
                }
            }
            $grant = $part->grant_id !== null ? ($resources['grants'][$part->grant_id] ?? null) : null;
            $expired = UsageStore::closed($grant, $at)
                ? MinorUnits::max('0', bcsub(bcsub('0', $held, 0), $used, 0)) : '0';
            $this->store->move($db, $space, $part, $fact->source, $at, $kind,
                $isIncluded ? $held : '0', $isIncluded ? '0' : $held, $expired, $isIncluded ? $used : '0', $isIncluded ? '0' : $used, $id);
        }
        if ($bindingWindowIds !== [] && ($totalHeldDelta !== '0' || $totalUsedDelta !== '0')) {
            $this->store->applyBindingWindowDeltas(
                $db, $space, $fact->source, $at, $kind, $id, $bindingWindowIds,
                $partsHeldByWindow, $partsUsedByWindow, $totalHeldDelta, $totalUsedDelta, $id,
            );
        }
        if ($settlePlan !== null) {
            /** @var list<stdClass> $persistedMovements */
            $persistedMovements = $this->store->table($db, 'trf_movements', $space)
                ->where('usage_revision_id', $id)
                ->get()
                ->all();
            $match = SettlePlanner::matchMovements($settlePlan['movements'], $persistedMovements);
            if (! $match['matched']) {
                throw new LogicException('Persisted settlement movements diverged from SettlePlanner.');
            }
        }
        if ($correctionPlan !== null) {
            /** @var list<stdClass> $persistedMovements */
            $persistedMovements = $this->store->table($db, 'trf_movements', $space)
                ->where('usage_revision_id', $id)
                ->get()
                ->all();
            $match = CorrectionPlanner::matchMovements($correctionPlan['movements'], $persistedMovements);
            if (! $match['matched']) {
                throw new LogicException('Persisted correction movements diverged from CorrectionPlanner.');
            }
        }
        if ($allocations !== []) {
            $db->table('trf_usage_allocations')->insert($allocations);
        }

        return new CommandEffect(ref: $id, body: $result);
    }

    /**
     * @param  Snapshot  $snapshot
     * @param  list<StoredPart>  $parts
     * @param  LockedParts  $resources
     * @param  array<string, numeric-string>  $prior
     * @param  list<string>  $bindingWindowIds
     * @return list<Slice>
     */
    private function slices(
        stdClass $snapshot, array $parts, array $resources, array $prior, bool $settling, DateTimeImmutable $at, array $bindingWindowIds = [],
    ): array {
        $slices = [];
        $bindingFree = [];
        if (! $settling) {
            foreach ($bindingWindowIds as $winId) {
                if (isset($resources['bindings'][$winId])) {
                    $limit = $resources['bindings'][$winId];
                    $bindingFree[$winId] = MinorUnits::max('0', bcsub(bcsub($limit->limit_minor, $limit->held, 0), $limit->used, 0));
                }
            }
        }
        foreach ($parts as $part) {
            $key = $part->id ?? 'record';
            $previous = $prior[$key] ?? '0';
            $isIncluded = $part->pool_id !== null;
            $kind = $isIncluded ? AllocationKind::Included : AllocationKind::Billable;
            $max = $isIncluded ? $part->included_max : $part->billable_max;
            $held = $settling ? $max : '0';
            if ($isIncluded) {
                $balance = $resources['pools'][$part->pool_id];
                $grant = $part->grant_id !== null ? ($resources['grants'][$part->grant_id] ?? null) : null;
                $free = match (true) {
                    $balance->granted === null => bcsub(self::NUMERIC_MAX, $balance->used, 0),
                    $settling => $held,
                    $balance->mode === 'capacity' => MinorUnits::max('0', bcsub($balance->granted, bcadd($balance->held, $balance->used, 0), 0)),
                    $grant !== null && ! UsageStore::closed($grant, $at) => QuotaStore::free($grant),
                    default => '0',
                };
                $free = MinorUnits::min($free, bcsub($max, $previous, 0));
                if (! $settling) {
                    $applicableWindows = $bindingWindowIds !== []
                        ? $bindingWindowIds
                        : ($part->binding_window_id === null ? [] : [$part->binding_window_id]);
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
                }
            } else {
                $consentWindowId = $part->consent_window_id ?? throw new LogicException('A paid part requires its consent window.');
                $cap = $resources['consents'][$consentWindowId];
                $consent = $snapshot->consent ?? throw new LogicException('A paid part requires its original consent.');
                $limit = MinorUnits::min($cap->cap_minor, $snapshot->consent_window_limit ?? $consent->cap_minor);
                $free = $settling ? $held : MinorUnits::max('0', bcsub(bcsub($limit, $cap->held, 0), $cap->used, 0));
                $free = MinorUnits::min($free, bcsub($max, $previous, 0));
            }
            $slices[] = compact('part', 'key', 'kind', 'held', 'previous', 'free');
        }

        return $slices;
    }

    private static function refKey(?stdClass $ref): ?string
    {
        return $ref === null ? null : CanonicalJson::encode($ref);
    }
}
