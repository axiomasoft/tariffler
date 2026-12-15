<?php

declare(strict_types=1);

namespace Tariffler\Quotas\Funding;

use DateTimeImmutable;
use Illuminate\Database\PostgresConnection;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Str;
use InvalidArgumentException;
use LogicException;
use stdClass;
use Tariffler\Core\Catalog\CatalogRejection;
use Tariffler\Core\Data\AdminProof;
use Tariffler\Core\Data\CanonicalJson;
use Tariffler\Core\Data\CommandReceipt;
use Tariffler\Core\Data\CoverageDecision;
use Tariffler\Core\Data\CoveragePath;
use Tariffler\Core\Data\Ref;
use Tariffler\Core\Database\CentralConnection;
use Tariffler\Core\Enums\DecisionOutcome;
use Tariffler\Core\Enums\DecisionReason;
use Tariffler\Core\Storage\CatalogStore;
use Tariffler\Quotas\Contracts\MeterDefinition;
use Tariffler\Quotas\Enums\MeterAggregation;
use Tariffler\Quotas\Enums\PoolMode;
use Tariffler\Quotas\Storage\LockOrder;
use Tariffler\Quotas\Storage\QuotaStore;

/**
 * @phpstan-import-type Binding from QuotaStore
 * @phpstan-import-type Consent from QuotaStore
 * @phpstan-import-type Window from QuotaStore
 *
 * @phpstan-type OpenWindow array{id: string, period_key: string, limit: string, held: string, used: string, available: string}
 */
final readonly class ConfigureFunding
{
    public const string REGISTER_METER = 'register_meter';

    public const string REGISTER_POOL = 'register_pool';

    public const string BIND_POOL = 'bind_pool';

    public const string SET_CONSENT = 'set_consent';

    public function __construct(private CatalogStore $catalog, private QuotaStore $store) {}

    public function registerMeter(AdminProof $proof, string $version, MeterDefinition $definition): CommandReceipt
    {
        $input = self::meterInput($version, $definition);
        $digest = CanonicalJson::commandDigest($input);

        return $this->command($proof, self::REGISTER_METER, 0, $input, function (PostgresConnection $db) use ($proof, $input, $digest): string {
            $existing = $this->store->query($db, 'trf_meters', $proof->spaceId)
                ->where('meter_key', $proof->resource)->where('version', $input['version'])->first(['id', 'digest']);
            if ($existing !== null) {
                if ($existing->digest !== $digest) {
                    throw new CatalogRejection('meter_version_conflict');
                }

                return self::rowId($existing);
            }

            $id = (string) Str::uuid();
            $db->table('trf_meters')->insert($input + [
                'space_id' => $proof->spaceId, 'id' => $id, 'meter_key' => $proof->resource, 'digest' => $digest,
            ]);

            return $id;
        });
    }

    public function registerPool(
        AdminProof $proof, Ref $owner, string $meterId, PoolMode $mode, FundingCalendar $calendar, ?string $capacity = null,
    ): CommandReceipt {
        $input = self::poolInput($owner, $meterId, $mode, $calendar, $capacity);
        $space = $proof->spaceId;

        return $this->command($proof, self::REGISTER_POOL, 0, $input, function (PostgresConnection $db, int $epoch, string $at) use (
            $proof, $input, $space, $mode, $capacity,
        ): string {
            /** @var string|null $aggregation */
            $aggregation = $this->store->query($db, 'trf_meters', $space)->where('id', $input['meter_id'])->value('aggregation');
            if ($aggregation === null || ($mode === PoolMode::Seats) !== ($aggregation === MeterAggregation::SeatOccupancy->value)) {
                throw new CatalogRejection('meter_incompatible');
            }
            if ($this->store->query($db, 'trf_pools', $space)->where('pool_key', $proof->resource)->exists()) {
                throw new CatalogRejection('pool_key_conflict');
            }
            $id = (string) Str::uuid();
            $pool = $input;
            unset($pool['capacity']);
            $db->table('trf_pools')->insert($pool + ['space_id' => $space, 'id' => $id, 'pool_key' => $proof->resource]);
            $db->table('trf_pool_balances')->insert([
                'space_id' => $space, 'pool_id' => $id, 'meter_id' => $input['meter_id'], 'mode' => $mode->value,
                'granted' => match ($mode) {
                    PoolMode::FiniteGrants => '0',
                    PoolMode::Seats, PoolMode::Capacity => $capacity,
                    PoolMode::Unlimited => null,
                },
            ]);
            if ($capacity !== null) {
                $kind = $mode === PoolMode::Seats ? 'seat_capacity' : 'pool_capacity';
                $this->store->movement($db, [
                    'space_id' => $space, 'pool_id' => $id, 'kind' => $kind, 'effect_key' => $kind.':'.$id,
                    'source_ref' => $proof->source->key(), 'delta_granted' => $capacity, 'effective_at' => $at,
                ]);
            }

            return $id;
        });
    }

    /** @param list<string> $spilloverPoolIds */
    public function bindPool(
        AdminProof $proof, int $expectedRevision, string $assignmentId, Ref $includedBasis, string $coverageSelector,
        Ref $scope, string $meterId, string $poolId, DateTimeImmutable $from, ?DateTimeImmutable $until = null,
        ?string $sublimitKey = null, ?string $sublimitMinor = null, ?FundingCalendar $calendar = null,
        array $spilloverPoolIds = [], string $scopeMode = 'exact_leaf',
    ): CommandReceipt {
        $input = self::bindingInput($assignmentId, $includedBasis, $coverageSelector, $scope, $meterId, $poolId,
            $from, $until, $sublimitKey, $sublimitMinor, $calendar, $spilloverPoolIds, $scopeMode);
        $space = $proof->spaceId;

        return $this->command($proof, self::BIND_POOL, $expectedRevision, $input, function (PostgresConnection $db, int $epoch, string $at) use (
            $proof, $space, $expectedRevision, $input,
        ): string {
            if (! $this->store->query($db, 'trf_assignments', $space)->where('id', $input['assignment_id'])->exists()) {
                throw new CatalogRejection('assignment_unavailable');
            }
            $spillover = $input['spillover_pool_ids'] ?? [];
            unset($input['spillover_pool_ids']);
            $allPools = $spillover === [] ? [$input['pool_id']] : $spillover;
            if ($this->store->query($db, 'trf_pools', $space)->whereIn('id', $allPools)
                ->where('meter_id', $input['meter_id'])->count() !== count(array_unique($allPools))) {
                throw new CatalogRejection('meter_incompatible');
            }
            if ($input['sublimit_key'] !== null && $this->store->query($db, 'trf_pool_bindings', $space)
                ->where('pool_id', $input['pool_id'])->where('sublimit_key', $input['sublimit_key'])
                ->where('scope_ref', '<>', $input['scope_ref'])->exists()) {
                throw new CatalogRejection('sublimit_scope_conflict');
            }

            $input['scope_mode'] ??= 'exact_leaf';
            $bindingId = $this->replacePolicy($db, 'trf_pool_bindings', 'binding_key', $proof, $expectedRevision, $input, $epoch, $at);
            $poolRows = [];
            foreach ($allPools as $priority => $orderedPoolId) {
                $poolRows[] = [
                    'space_id' => $space,
                    'binding_id' => $bindingId,
                    'rank' => $priority + 1,
                    'role' => $priority === 0 ? 'primary_included' : 'secondary_topup',
                    'sublimit_key' => $priority === 0 ? $input['sublimit_key'] : null,
                    'pool_id' => $orderedPoolId,
                    'meter_id' => $input['meter_id'],
                ];
            }
            $this->store->insert($db, 'trf_pool_binding_pools', $poolRows);

            return $bindingId;
        });
    }

    public function setConsent(
        AdminProof $proof, int $expectedRevision, string $bucketKey, Ref $overageBasis, Ref $payer, Ref $signer,
        Ref $agreement, string $agreementRevision, Ref $component, string $meterId, string $unit, string $cap,
        FundingCalendar $calendar, string $mode, Ref $evidence, string $evidenceDigest, DateTimeImmutable $from,
        ?DateTimeImmutable $until = null, ?Ref $priceRef = null, ?string $billingRouteVersion = null,
    ): CommandReceipt {
        $input = self::consentInput($bucketKey, $overageBasis, $payer, $signer, $agreement, $agreementRevision, $component,
            $meterId, $unit, $cap, $calendar, $mode, $evidence, $evidenceDigest, $from, $until, $priceRef, $billingRouteVersion);

        return $this->command($proof, self::SET_CONSENT, $expectedRevision, $input, function (PostgresConnection $db, int $epoch, string $at) use (
            $proof, $expectedRevision, $input, $from, $until,
        ): string {
            $space = $proof->spaceId;
            if (! $this->store->query($db, 'trf_meters', $space)->where('id', $input['meter_id'])->where('unit', $input['unit'])->exists()) {
                throw new CatalogRejection('meter_incompatible');
            }
            $id = $this->replacePolicy($db, 'trf_consents', 'consent_key', $proof, $expectedRevision,
                $input + ['price_ref' => null, 'billing_route_version' => null], $epoch, $at);
            $now = new DateTimeImmutable($at);
            if ($from <= $now && ($until === null || $now < $until)) {
                $this->materializeConsentWindows($db, $space, $epoch, $id, [$now], requireUnambiguous: false);
            }

            return $id;
        });
    }

    /** @return array{binding: ?Binding, reason: ?DecisionReason} */
    public function resolveBinding(
        string $space, CoverageDecision $decision, string $meterId, DateTimeImmutable $at, ?Ref $allowedCommonScope = null,
        ?string $coveragePath = null,
    ): array {
        return $this->store->snapshot(fn (PostgresConnection $db): array => $this->bindingAt($db, $space, $decision, $meterId, $at, $allowedCommonScope, $coveragePath));
    }

    /**
     * @internal
     *
     * @return array{binding: ?Binding, reason: ?DecisionReason}
     */
    public function bindingAt(
        PostgresConnection $db, string $space, CoverageDecision $decision, string $meterId, DateTimeImmutable $at, ?Ref $allowedCommonScope = null,
        ?string $coveragePath = null,
    ): array {
        if ($decision->outcome !== DecisionOutcome::Allow || $decision->assignmentId === null || $decision->includedFunding === null
            || $decision->coverageSelector === null || $decision->scopeRef === null) {
            return ['binding' => null, 'reason' => DecisionReason::MissingPoolBinding];
        }
        $epoch = $decision->policyEpoch ?? $this->store->policyEpoch($db, $space);
        $base = $this->store->policyAt($this->store->query($db, 'trf_pool_bindings', $space), $at, $epoch)
            ->where('assignment_id', Ref::normalizeId($decision->assignmentId))
            ->where('included_basis_ref', $decision->includedFunding->key())
            ->where('meter_id', Ref::normalizeId($meterId));

        $selectors = [Ref::normalizeId($decision->coverageSelector)];
        if ($coveragePath !== null) {
            foreach (array_reverse(CoveragePath::ancestors($coveragePath)) as $ancestor) {
                if (! in_array($ancestor, $selectors, true)) {
                    $selectors[] = $ancestor;
                }
            }
        }

        $binding = null;
        foreach ($selectors as $selector) {
            $query = (clone $base)->where('coverage_selector', $selector);
            /** @var Binding|null $binding */
            $binding = (clone $query)->where('scope_ref', $decision->scopeRef->key())->first();
            if ($binding === null && $allowedCommonScope !== null) {
                /** @var Binding|null $binding */
                $binding = $query->where('scope_ref', $allowedCommonScope->key())->first();
            }
            if ($binding !== null) {
                break;
            }
        }

        return ['binding' => $binding, 'reason' => $binding === null ? DecisionReason::MissingPoolBinding : null];
    }

    /**
     * Resolve deterministic ordered pool IDs for a binding (primary pool + spillover pools).
     *
     * @param  Binding  $binding
     * @return list<string>
     */
    public function bindingPools(PostgresConnection $db, string $space, stdClass $binding): array
    {
        return array_values($this->rankedPools($db, $space, $binding));
    }

    /**
     * @param  Binding  $binding
     * @return array<int,string> Pool IDs keyed by their persisted rank.
     */
    public function rankedPools(PostgresConnection $db, string $space, stdClass $binding): array
    {
        /** @var array<int,string> $pools */
        $pools = $this->store->query($db, 'trf_pool_binding_pools', $space)
            ->where('binding_id', $binding->id)->orderBy('rank')->pluck('pool_id', 'rank')->all();

        return $pools === [] ? [1 => $binding->pool_id] : $pools;
    }

    /**
     * Collect all applicable bindings (selected binding plus hierarchical coveragePath ancestors), deduplicated.
     *
     * @internal
     *
     * @param  Binding|null  $selectedBinding
     * @return list<Binding>
     */
    public function applicableBindings(
        PostgresConnection $db,
        string $space,
        CoverageDecision $decision,
        string $meterId,
        DateTimeImmutable $at,
        ?string $coveragePath = null,
        ?stdClass $selectedBinding = null,
    ): array {
        $bindings = [];
        $seen = [];
        if ($coveragePath !== null && $decision->outcome === DecisionOutcome::Allow
            && $decision->assignmentId !== null && $decision->includedFunding !== null && $decision->scopeRef !== null) {
            $ancestors = CoveragePath::ancestors($coveragePath);
            $epoch = $decision->policyEpoch ?? $this->store->policyEpoch($db, $space);
            /** @var list<Binding> $rows */
            $rows = $this->store->policyAt($this->store->query($db, 'trf_pool_bindings', $space), $at, $epoch)
                ->where('assignment_id', Ref::normalizeId($decision->assignmentId))
                ->where('included_basis_ref', $decision->includedFunding->key())
                ->where('scope_ref', $decision->scopeRef->key())
                ->where('meter_id', Ref::normalizeId($meterId))
                ->whereIn('coverage_selector', $ancestors)
                ->get()
                ->all();

            $bySelector = [];
            foreach ($rows as $row) {
                $bySelector[$row->coverage_selector] = $row;
            }
            foreach ($ancestors as $ancestor) {
                $row = $bySelector[$ancestor] ?? null;
                if ($row !== null && ! isset($seen[$row->id])) {
                    $seen[$row->id] = true;
                    $bindings[] = $row;
                }
            }
        }
        if ($decision->coveragePath !== [] && $decision->assignmentId !== null && $decision->includedFunding !== null) {
            $epoch = $decision->policyEpoch ?? $this->store->policyEpoch($db, $space);
            foreach ($decision->coveragePath as $hop) {
                /** @var list<Binding> $ancestors */
                $ancestors = $this->store->policyAt($this->store->query($db, 'trf_pool_bindings', $space), $at, $epoch)
                    ->where('scope_mode', 'ancestor_hop')->where('assignment_id', $decision->assignmentId)
                    ->where('included_basis_ref', $decision->includedFunding->key())->where('meter_id', $meterId)
                    ->where('coverage_selector', $hop->coverageKey)->whereIn('scope_ref', [$hop->fromRef->key(), $hop->beneficiaryRef->key()])
                    ->get()->all();
                foreach ($ancestors as $ancestor) {
                    if (! isset($seen[$ancestor->id])) {
                        $bindings[] = $ancestor;
                        $seen[$ancestor->id] = true;
                    }
                }
            }
        }
        if ($selectedBinding !== null && ! isset($seen[$selectedBinding->id])) {
            $bindings[] = $selectedBinding;
        }

        return $bindings;
    }

    /**
     * Materialize and lock all binding windows for the given bindings in a single D6 ORDER BY id ASC pass.
     *
     * @internal
     *
     * @param  list<Binding>  $bindings
     * @return array<string, array{id: string, period_key: string, limit: string, held: string, used: string, available: string, binding_ids: list<string>}>
     */
    public function materializeBindingWindowsBatch(
        PostgresConnection $db,
        string $space,
        int $epoch,
        array $bindings,
        DateTimeImmutable $at,
    ): array {
        LockOrder::lockByColumn($db, $space, 'trf_pool_bindings', 'id', array_column($bindings, 'id'));
        $entries = [];
        foreach ($bindings as $binding) {
            if ($binding->sublimit_key === null || $binding->sublimit_minor === null) {
                continue;
            }
            $this->checkEffective($db, 'trf_pool_bindings', $space, $binding->id, $at, $epoch);
            $calendar = QuotaStore::calendar($binding->sublimit_calendar_ref, $binding->sublimit_calendar_version, $binding->sublimit_calendar_rules);
            $period = $calendar->period($at);
            $entryKey = $binding->pool_id.'|'.$binding->sublimit_key.'|'.$period['key'];
            if (isset($entries[$entryKey])) {
                $entries[$entryKey]['binding_ids'][] = $binding->id;
                $entries[$entryKey]['limit'] = MinorUnits::min($entries[$entryKey]['limit'], $binding->sublimit_minor);

                continue;
            }
            $entries[$entryKey] = [
                'pool_id' => $binding->pool_id,
                'sublimit_key' => $binding->sublimit_key,
                'period_key' => $period['key'],
                'period' => $period,
                'calendar_version' => $calendar->version,
                'limit' => $binding->sublimit_minor,
                'binding_ids' => [$binding->id],
                'ancestor' => $binding->scope_mode === 'ancestor_hop',
            ];
        }
        if ($entries === []) {
            return [];
        }

        ksort($entries, SORT_STRING);
        $rows = [];
        foreach ($entries as $entry) {
            $rows[] = QuotaStore::row($space, [
                'ancestor' => $entry['ancestor'],
                'pool_id' => $entry['pool_id'],
                'sublimit_key' => $entry['sublimit_key'],
                'period_key' => $entry['period_key'],
                'starts_at' => CatalogStore::timestamp($entry['period']['start']),
                'ends_at' => CatalogStore::timestamp($entry['period']['end']),
                'limit_minor' => $entry['limit'],
                'calendar_version' => $entry['calendar_version'],
            ]);
        }
        $this->store->insert($db, 'trf_binding_windows', $rows, ignoreConflicts: true);

        $entryList = array_values($entries);
        /** @var list<stdClass&object{id: string, pool_id: string, sublimit_key: string, period_key: string, starts_at: string, ends_at: string, limit_minor: numeric-string, held: numeric-string, used: numeric-string}> $locked */
        $locked = $this->store->query($db, 'trf_binding_windows', $space)
            ->where(function (Builder $query) use ($entryList): void {
                foreach ($entryList as $entry) {
                    $query->orWhere(static function (Builder $sub) use ($entry): void {
                        $sub->where('pool_id', $entry['pool_id'])
                            ->where('sublimit_key', $entry['sublimit_key'])
                            ->where('period_key', $entry['period_key']);
                    });
                }
            })
            ->orderBy('ancestor')->orderBy('id')
            ->lock('for no key update')
            ->get()
            ->all();

        $result = [];
        foreach ($locked as $window) {
            $entryKey = $window->pool_id.'|'.$window->sublimit_key.'|'.$window->period_key;
            $entry = $entries[$entryKey] ?? null;
            if ($entry === null) {
                continue;
            }
            QuotaStore::verifyPeriod($entry['period'], $window);
            $committed = bcadd($window->held, $window->used, 0);
            $targetLimit = MinorUnits::max($committed, $entry['limit']);
            if ($window->limit_minor !== $targetLimit) {
                $this->store->query($db, 'trf_binding_windows', $space)->where('id', $window->id)->update(['limit_minor' => $targetLimit]);
            }
            $result[$window->id] = [
                'id' => $window->id,
                'period_key' => $entry['period_key'],
                'limit' => $entry['limit'],
                'held' => $window->held,
                'used' => $window->used,
                'available' => MinorUnits::max('0', bcsub($entry['limit'], $committed, 0)),
                'binding_ids' => $entry['binding_ids'],
            ];
        }
        if (count($result) !== count($entries)) {
            throw new CatalogRejection('window_period_conflict');
        }

        return $result;
    }

    /**
     * Read sublimit availability across selected and ancestor bindings inside a read-only snapshot.
     *
     * @internal
     *
     * @param  Binding|null  $selectedBinding
     * @return array{selected_limit: ?numeric-string, selected_remaining: ?numeric-string, selected_window_id: ?string, min_limit: ?numeric-string, min_remaining: ?numeric-string}
     */
    public function readSublimitsAt(
        PostgresConnection $db,
        string $space,
        CoverageDecision $decision,
        string $meterId,
        DateTimeImmutable $at,
        ?string $coveragePath = null,
        ?stdClass $selectedBinding = null,
    ): array {
        $bindings = $this->applicableBindings($db, $space, $decision, $meterId, $at, $coveragePath, $selectedBinding);
        $selectedLimit = null;
        $selectedRemaining = null;
        $selectedWindowId = null;
        $minLimit = null;
        $minRemaining = null;

        foreach ($bindings as $binding) {
            if ($binding->sublimit_minor === null || $binding->sublimit_key === null) {
                continue;
            }
            $calendar = QuotaStore::calendar($binding->sublimit_calendar_ref, $binding->sublimit_calendar_version, $binding->sublimit_calendar_rules);
            $period = $calendar->period($at);
            /** @var Window|null $window */
            $window = $this->store->query($db, 'trf_binding_windows', $space)
                ->where('pool_id', $binding->pool_id)
                ->where('sublimit_key', $binding->sublimit_key)
                ->where('period_key', $period['key'])
                ->first();
            $limit = $binding->sublimit_minor;
            if ($window === null) {
                $remaining = $limit;
                $windowId = null;
            } else {
                QuotaStore::verifyPeriod($period, $window);
                $remaining = MinorUnits::max('0', bcsub($limit, bcadd($window->held, $window->used, 0), 0));
                $windowId = $window->id;
            }

            if ($selectedBinding !== null && $binding->id === $selectedBinding->id) {
                $selectedLimit = $limit;
                $selectedRemaining = $remaining;
                $selectedWindowId = $windowId;
            }
            $minLimit = $minLimit === null ? $limit : MinorUnits::min($minLimit, $limit);
            $minRemaining = $minRemaining === null ? $remaining : MinorUnits::min($minRemaining, $remaining);
        }

        return [
            'selected_limit' => $selectedLimit,
            'selected_remaining' => $selectedRemaining,
            'selected_window_id' => $selectedWindowId,
            'min_limit' => $minLimit,
            'min_remaining' => $minRemaining,
        ];
    }

    /**
     * Evaluate hierarchical ltree-compatible coveragePath sublimits from root ancestor to leaf.
     *
     * @return array{available: ?numeric-string, windows: list<OpenWindow>, bindings: list<Binding>}
     */
    public function hierarchicalSublimits(
        PostgresConnection $db,
        string $space,
        CoverageDecision $decision,
        string $meterId,
        DateTimeImmutable $at,
        string $coveragePath,
    ): array {
        $bindings = $this->applicableBindings($db, $space, $decision, $meterId, $at, $coveragePath);
        if ($bindings === []) {
            return ['available' => null, 'windows' => [], 'bindings' => []];
        }
        $epoch = $decision->policyEpoch ?? $this->store->policyEpoch($db, $space);
        $locked = $this->materializeBindingWindowsBatch($db, $space, $epoch, $bindings, $at);
        $windows = [];
        $minAvailable = null;
        foreach ($locked as $window) {
            $windows[] = [
                'id' => $window['id'],
                'period_key' => $window['period_key'],
                'limit' => $window['limit'],
                'held' => $window['held'],
                'used' => $window['used'],
                'available' => $window['available'],
            ];
            $available = MinorUnits::validate($window['available']);
            $minAvailable = $minAvailable === null ? $available : MinorUnits::min($minAvailable, $available);
        }

        return ['available' => $minAvailable, 'windows' => $windows, 'bindings' => $bindings];
    }

    /** @return Consent|null A missing or ambiguous consent closes paid admission. */
    public function resolveConsent(
        string $space, Ref $overageBasis, string $meterId, DateTimeImmutable $at, ?int $knownEpoch = null, ?Ref $payer = null,
    ): ?stdClass {
        return $this->store->snapshot(fn (PostgresConnection $db): ?stdClass => $this->consentAt($db, $space, $overageBasis, $meterId, $at, $knownEpoch, $payer));
    }

    /**
     * @internal
     *
     * @return Consent|null
     */
    public function consentAt(
        PostgresConnection $db, string $space, Ref $overageBasis, string $meterId, DateTimeImmutable $at, ?int $knownEpoch, ?Ref $payer,
    ): ?stdClass {
        $query = $this->store->policyAt($this->store->query($db, 'trf_consents', $space), $at, $knownEpoch ?? $this->store->policyEpoch($db, $space))
            ->where('overage_basis_ref', $overageBasis->key())->where('meter_id', Ref::normalizeId($meterId));
        /** @var list<Consent> $rows */
        $rows = $query->limit(2)->get()->all();

        return count($rows) === 1 && ($payer === null || $payer->key() === $rows[0]->payer_ref) ? $rows[0] : null;
    }

    /**
     * @param  list<DateTimeImmutable>  $dates
     * @return array<string, OpenWindow>
     */
    public function openBindingWindows(string $space, string $bindingId, array $dates): array
    {
        return $this->open(function (PostgresConnection $db) use ($space, $bindingId, $dates): array {
            $epoch = $this->store->policyEpoch($db, $space, lock: true);

            return $this->materializeBindingWindows($db, $space, $epoch, $bindingId, $dates, lockPool: true);
        });
    }

    /**
     * @internal The caller holds the policy fence. Reserve already holds the pool balance lock.
     *
     * @param  list<DateTimeImmutable>  $dates
     * @return array<string, OpenWindow>
     */
    public function materializeBindingWindows(
        PostgresConnection $db, string $space, int $epoch, string $bindingId, array $dates, bool $lockPool = false,
    ): array {
        /** @var Binding|null $binding */
        $binding = $this->store->query($db, 'trf_pool_bindings', $space)->where('id', Ref::normalizeId($bindingId))
            ->whereRaw('known @> ?::bigint', [$epoch])->first();
        if ($binding === null || $binding->sublimit_key === null || $binding->sublimit_minor === null) {
            throw new CatalogRejection('binding_sublimit_unavailable');
        }
        if ($lockPool) {
            $this->store->lockPools($db, $space, [$binding->pool_id]);
        }
        $calendar = QuotaStore::calendar($binding->sublimit_calendar_ref, $binding->sublimit_calendar_version, $binding->sublimit_calendar_rules);
        $key = ['pool_id' => $binding->pool_id, 'sublimit_key' => $binding->sublimit_key, 'ancestor' => $binding->scope_mode === 'ancestor_hop'];
        $periods = [];
        foreach ($dates as $date) {
            $this->checkEffective($db, 'trf_pool_bindings', $space, $binding->id, $date, $epoch);
            $period = $calendar->period($date);
            $periods[$period['key']] = $period + ['limit' => $binding->sublimit_minor];
        }

        return $this->windows($db, 'trf_binding_windows', 'limit_minor', $space, $key, $calendar->version, $periods);
    }

    /**
     * @param  list<DateTimeImmutable>  $dates
     * @return array<string, OpenWindow>
     */
    public function openConsentWindows(string $space, string $consentId, array $dates): array
    {
        return $this->open(function (PostgresConnection $db) use ($space, $consentId, $dates): array {
            $epoch = $this->store->policyEpoch($db, $space, lock: true);

            return $this->materializeConsentWindows($db, $space, $epoch, $consentId, $dates);
        });
    }

    /**
     * @param  list<DateTimeImmutable>  $dates
     * @return array<string, OpenWindow>
     */
    public function materializeConsentWindows(
        PostgresConnection $db, string $space, int $epoch, string $consentId, array $dates, bool $requireUnambiguous = true,
        bool $preserveLimit = false,
    ): array {
        /** @var Consent|null $consent */
        $consent = $this->store->query($db, 'trf_consents', $space)->where('id', Ref::normalizeId($consentId))
            ->whereRaw('known @> ?::bigint', [$epoch])->first();
        if ($consent === null) {
            throw new CatalogRejection('consent_unavailable');
        }
        $calendar = QuotaStore::calendar($consent->calendar_ref, $consent->calendar_version, $consent->calendar_rules);
        $key = ['bucket_key' => $consent->bucket_key, 'payer_ref' => $consent->payer_ref, 'meter_id' => $consent->meter_id];
        $periods = [];
        sort($dates);
        foreach ($dates as $date) {
            $period = $calendar->period($date);
            $active = $this->store->policyAt($this->store->query($db, 'trf_consents', $space)->where($key), $date, $epoch);
            if (! (clone $active)->where('id', $consent->id)->exists()) {
                throw new CatalogRejection('consent_unavailable');
            }
            if ($requireUnambiguous && $this->store->policyAt($this->store->query($db, 'trf_consents', $space), $date, $epoch)
                ->where('overage_basis_ref', $consent->overage_basis_ref)->where('meter_id', $consent->meter_id)->count() !== 1) {
                throw new CatalogRejection('consent_ambiguous');
            }
            $cap = $consent->cap_minor;
            /** @var Consent $member */
            foreach ($active->get() as $member) {
                $memberCalendar = QuotaStore::calendar($member->calendar_ref, $member->calendar_version, $member->calendar_rules);
                if ($memberCalendar->period($date) != $period) {
                    throw new CatalogRejection('consent_calendar_conflict');
                }
                $cap = MinorUnits::min($cap, $member->cap_minor);
            }
            $periods[$period['key']] = $period + ['limit' => $cap];
        }

        return $this->windows($db, 'trf_consent_windows', 'cap_minor', $space, $key, $calendar->version, $periods, $preserveLimit);
    }

    /**
     * @param  'trf_binding_windows'|'trf_consent_windows'  $table
     * @param  'limit_minor'|'cap_minor'  $limitColumn
     * @param  array<string, string|bool>  $key
     * @param  array<string, array{key: string, start: DateTimeImmutable, end: DateTimeImmutable, limit: numeric-string}>  $periods
     * @return array<string, OpenWindow>
     */
    private function windows(
        PostgresConnection $db, string $table, string $limitColumn, string $space, array $key, string $version, array $periods,
        bool $preserveLimit = false,
    ): array {
        if ($periods === []) {
            return [];
        }
        // Insert in a common order when concurrent callers open overlapping batches.
        ksort($periods);
        $rows = [];
        foreach ($periods as $period) {
            $rows[] = QuotaStore::row($space, $key + [
                'period_key' => $period['key'], 'starts_at' => CatalogStore::timestamp($period['start']),
                'ends_at' => CatalogStore::timestamp($period['end']), $limitColumn => $period['limit'], 'calendar_version' => $version,
            ]);
        }
        $this->store->insert($db, $table, $rows, ignoreConflicts: true);
        // A pool, sublimit and period identify the window across binding revisions.
        unset($key['ancestor']);
        $query = $this->store->query($db, $table, $space)->where($key);
        $selected = (clone $query)->whereRaw(
            'period_key = ANY (ARRAY(SELECT jsonb_array_elements_text(?::jsonb)))',
            [json_encode(array_keys($periods), JSON_THROW_ON_ERROR)],
        );
        $result = [];
        /** @var Window $window */
        foreach ($selected->orderBy('id')->lock('for no key update')->get() as $window) {
            $period = $periods[$window->period_key];
            QuotaStore::verifyPeriod($period, $window);
            $committed = bcadd($window->held, $window->used, 0);
            $limit = $period['limit'];
            if ($preserveLimit) {
                // A historical approval cannot reinstate a superseded shared cap.
                $storedLimit = $window->{$limitColumn} ?? null;
                if (! is_string($storedLimit)) {
                    throw new LogicException('A budget window must have an exact decimal limit.');
                }
                $limit = MinorUnits::min($limit, MinorUnits::validate($storedLimit));
            } else {
                (clone $query)->where('id', $window->id)->update([$limitColumn => MinorUnits::max($committed, $limit)]);
            }
            $result[$period['key']] = [
                'id' => $window->id, 'period_key' => $period['key'], 'limit' => $limit,
                'held' => $window->held, 'used' => $window->used,
                'available' => MinorUnits::max('0', bcsub($limit, $committed, 0)),
            ];
        }
        if (count($result) !== count($periods)) {
            throw new CatalogRejection('window_period_conflict');
        }

        return $result;
    }

    /** @param 'trf_pool_bindings'|'trf_consents' $table */
    private function checkEffective(PostgresConnection $db, string $table, string $space, string $id, DateTimeImmutable $at, int $epoch): void
    {
        if (! $this->store->policyAt($this->store->query($db, $table, $space)->where('id', $id), $at, $epoch)->exists()) {
            throw new CatalogRejection('funding_policy_unavailable');
        }
    }

    /**
     * @param  \Closure(PostgresConnection): array<string, OpenWindow>  $open
     * @return array<string, OpenWindow>
     */
    private function open(\Closure $open): array
    {
        $db = CentralConnection::database();

        return $db->transaction(static function () use ($db, $open): array {
            $db->selectOne("SELECT set_config('lock_timeout', ?, true)", [Config::integer('tariffler.lock_timeout_ms', 2000).'ms'], false);

            return $open($db);
        });
    }

    /**
     * @param  'trf_pool_bindings'|'trf_consents'  $table
     * @param  'binding_key'|'consent_key'  $keyColumn
     * @param  array<string, int|string|null>  $input
     */
    private function replacePolicy(
        PostgresConnection $db, string $table, string $keyColumn, AdminProof $proof, int $expected, array $input, int $epoch, string $at,
    ): string {
        $space = $proof->spaceId;
        $key = $proof->resource;
        $existing = $this->store->query($db, $table, $space)->where($keyColumn, $key);
        /** @var int|string|null $revision */
        $revision = $existing->max('revision');
        if ((int) $revision !== $expected) {
            throw new CatalogRejection('stale_revision');
        }
        $valid = $input['valid'];
        unset($input['valid']);
        $id = (string) Str::uuid();
        $row = $input + [
            'space_id' => $space, $keyColumn => $key, 'id' => $id,
            'valid' => $valid, 'known' => "[$epoch,)", 'recorded_at' => $at, 'revision' => $expected + 1, 'segment' => 1,
        ];
        $relation = $db->getQueryGrammar()->wrapTable($table);
        $columns = implode(', ', array_keys($input));
        $db->update("UPDATE $relation SET known = int8range(lower(known), ?::bigint, '[)')
            WHERE space_id = ? AND $keyColumn = ? AND upper_inf(known) AND valid && ?::tstzrange", [$epoch, $space, $key, $valid]);
        $db->table($table)->insert($row);
        $db->insert("INSERT INTO $relation (space_id, $keyColumn, id, valid, known, recorded_at, revision, segment, $columns)
            SELECT space_id, $keyColumn, gen_random_uuid(), remainder.valid, int8range(?::bigint, NULL, '[)'), ?, ?,
                row_number() OVER (ORDER BY lower(remainder.valid), id) + 1, $columns
            FROM $relation
            CROSS JOIN LATERAL unnest(tstzmultirange($relation.valid) - tstzmultirange(?::tstzrange)) AS remainder(valid)
            WHERE space_id = ? AND $keyColumn = ? AND upper(known) = ?::bigint",
            [$epoch, $at, $expected + 1, $valid, $space, $key, $epoch]);
        if ($table === 'trf_pool_bindings') {
            $pools = $db->getQueryGrammar()->wrapTable('trf_pool_binding_pools');
            // Each retained interval is contained in exactly one superseded segment.
            $db->insert("INSERT INTO $pools (space_id, binding_id, rank, role, sublimit_key, pool_id, meter_id)
                SELECT pools.space_id, retained.id, pools.rank, pools.role, pools.sublimit_key, pools.pool_id, pools.meter_id
                FROM $relation AS retained
                JOIN $relation AS original ON original.space_id = retained.space_id
                    AND original.binding_key = retained.binding_key AND original.valid @> retained.valid
                JOIN $pools AS pools ON pools.space_id = original.space_id AND pools.binding_id = original.id
                WHERE retained.space_id = ? AND retained.binding_key = ? AND retained.revision = ?
                    AND retained.segment > 1 AND upper(original.known) = ?::bigint",
                [$space, $key, $expected + 1, $epoch]);
        }

        return $id;
    }

    /**
     * @param  array<string, mixed>  $input
     * @param  callable(PostgresConnection, int, string): string  $write
     */
    private function command(AdminProof $proof, string $action, int $expected, array $input, callable $write): CommandReceipt
    {
        return $this->catalog->command($proof->spaceId, $proof, $action, $proof->resource, $proof->operationKey, $expected, $input, $write);
    }

    private static function rowId(stdClass $row): string
    {
        /** @var string */
        return $row->id;
    }

    /** @return array{version: string, unit: string, scale: int, aggregation: string, dimension_schema: string, handler_id: string, handler_version: string} */
    public static function meterInput(string $version, MeterDefinition $definition): array
    {
        $description = $definition->describe();
        $id = $definition->id();
        $handlerVersion = $definition->version();
        if ($version === '' || $id === '' || $handlerVersion === '' || $description['unit'] === ''
            || $description['scale'] < 0 || $description['scale'] > 38) {
            throw new InvalidArgumentException('Invalid meter definition.');
        }

        return [
            'version' => $version, 'unit' => $description['unit'], 'scale' => $description['scale'],
            'aggregation' => $description['aggregation']->value,
            'dimension_schema' => CanonicalJson::encode((object) $description['dimension_schema']),
            'handler_id' => $id, 'handler_version' => $handlerVersion,
        ];
    }

    /** @return array{owner_ref: string, meter_id: string, mode: string, calendar_ref: string, calendar_version: string, calendar_rules: string, capacity: ?string} */
    public static function poolInput(Ref $owner, string $meterId, PoolMode $mode, FundingCalendar $calendar, ?string $capacity = null): array
    {
        if (($capacity !== null) !== in_array($mode, [PoolMode::Seats, PoolMode::Capacity], true)) {
            throw new InvalidArgumentException('Seat and capacity pools require an explicit capacity.');
        }

        return [
            'owner_ref' => $owner->key(), 'meter_id' => Ref::normalizeId($meterId), 'mode' => $mode->value,
            'calendar_ref' => $calendar->ref->key(), 'calendar_version' => $calendar->version, 'calendar_rules' => CanonicalJson::encode($calendar->rules()),
            'capacity' => $capacity === null ? null : MinorUnits::validate($capacity),
        ];
    }

    /**
     * @param  list<string>  $spilloverPoolIds
     * @return array{assignment_id: string, included_basis_ref: string, coverage_selector: string, scope_ref: string,
     *     meter_id: string, pool_id: string, sublimit_key: ?string, sublimit_minor: ?numeric-string, sublimit_calendar_ref: ?string,
     *     sublimit_calendar_version: ?string, sublimit_calendar_rules: ?string, valid: string, scope_mode?: string, spillover_pool_ids?: list<string>}
     */
    public static function bindingInput(
        string $assignmentId, Ref $includedBasis, string $coverageSelector, Ref $scope, string $meterId, string $poolId,
        DateTimeImmutable $from, ?DateTimeImmutable $until = null, ?string $sublimitKey = null,
        ?string $sublimitMinor = null, ?FundingCalendar $calendar = null, array $spilloverPoolIds = [], string $scopeMode = 'exact_leaf',
    ): array {
        if ($coverageSelector === '' || $sublimitKey === '' || ($sublimitKey !== null) !== ($sublimitMinor !== null)
            || ($sublimitKey !== null) !== ($calendar !== null)) {
            throw new InvalidArgumentException('A binding requires a selector and a complete sublimit when specified.');
        }

        if (! in_array($scopeMode, ['exact_leaf', 'ancestor_hop'], true)) {
            throw new InvalidArgumentException('Unknown binding scope mode.');
        }
        $primaryPool = Ref::normalizeId($poolId);
        $input = [
            'assignment_id' => Ref::normalizeId($assignmentId), 'included_basis_ref' => $includedBasis->key(),
            'coverage_selector' => Ref::normalizeId($coverageSelector), 'scope_ref' => $scope->key(),
            'meter_id' => Ref::normalizeId($meterId), 'pool_id' => $primaryPool,
            'sublimit_key' => Ref::normalizeId($sublimitKey), 'sublimit_minor' => $sublimitMinor === null ? null : MinorUnits::validate($sublimitMinor),
            'sublimit_calendar_ref' => $calendar?->ref->key(), 'sublimit_calendar_version' => $calendar?->version,
            'sublimit_calendar_rules' => $calendar === null ? null : CanonicalJson::encode($calendar->rules()),
            'valid' => CatalogStore::validRange($from, $until),
        ];

        if ($scopeMode !== 'exact_leaf') {
            $input['scope_mode'] = $scopeMode;
        }
        if ($spilloverPoolIds !== []) {
            $ordered = [$primaryPool];
            foreach ($spilloverPoolIds as $spilloverPoolId) {
                $normalized = Ref::normalizeId($spilloverPoolId);
                if (! in_array($normalized, $ordered, true)) {
                    $ordered[] = $normalized;
                }
            }
            $input['spillover_pool_ids'] = $ordered;
        }

        return $input;
    }

    /** @return array<string, string> */
    public static function consentInput(
        string $bucketKey, Ref $overageBasis, Ref $payer, Ref $signer, Ref $agreement, string $agreementRevision,
        Ref $component, string $meterId, string $unit, string $cap, FundingCalendar $calendar, string $mode,
        Ref $evidence, string $evidenceDigest, DateTimeImmutable $from, ?DateTimeImmutable $until = null, ?Ref $priceRef = null, ?string $billingRouteVersion = null,
    ): array {
        if ($bucketKey === '' || $agreementRevision === '' || $unit === '' || $mode === '' || preg_match('/\A[0-9a-f]{64}\z/', $evidenceDigest) !== 1) {
            throw new InvalidArgumentException('A consent requires a bucket, unit and signed evidence.');
        }

        if (($priceRef === null) !== ($billingRouteVersion === null) || $billingRouteVersion === '') {
            throw new InvalidArgumentException('A billing route requires both a price reference and a route version.');
        }

        return [
            'bucket_key' => Ref::normalizeId($bucketKey), 'overage_basis_ref' => $overageBasis->key(), 'payer_ref' => $payer->key(),
            'signer_ref' => $signer->key(), 'agreement_ref' => $agreement->key(), 'agreement_revision' => $agreementRevision,
            'component_ref' => $component->key(), 'meter_id' => Ref::normalizeId($meterId), 'unit' => $unit,
            'cap_minor' => MinorUnits::validate($cap), 'calendar_ref' => $calendar->ref->key(), 'calendar_version' => $calendar->version,
            'calendar_rules' => CanonicalJson::encode($calendar->rules()), 'mode' => $mode, 'evidence_ref' => $evidence->key(),
            'evidence_digest' => $evidenceDigest, 'valid' => CatalogStore::validRange($from, $until),
        ] + ($priceRef === null || $billingRouteVersion === null ? [] : [
            'price_ref' => $priceRef->key(), 'billing_route_version' => $billingRouteVersion,
        ]);
    }
}
