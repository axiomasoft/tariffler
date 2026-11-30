<?php

declare(strict_types=1);

namespace Tariffler\Quotas\Storage;

use Closure;
use DateTimeImmutable;
use Illuminate\Database\PostgresConnection;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Str;
use LogicException;
use stdClass;
use Tariffler\Core\Data\CanonicalJson;
use Tariffler\Core\Data\Ref;
use Tariffler\Core\Database\CentralConnection;
use Tariffler\Core\Storage\CatalogStore;
use Tariffler\Quotas\Funding\FundingCalendar;

/**
 * @phpstan-type Balance stdClass&object{pool_id: string, meter_id: string, mode: string, granted: ?numeric-string, held: numeric-string, used: numeric-string, expired: numeric-string, frozen: numeric-string}
 * @phpstan-type Grant stdClass&object{id: string, pool_id: string, granted: numeric-string, held: numeric-string, used: numeric-string, expired: numeric-string, frozen: numeric-string, priority: int, starts_at: string, expires_at: ?string, voided_at: ?string, void_source_ref: ?string, schedule_ref: ?string, funding_evidence: string, agreement_revision: string, beneficiary_ref: string}
 * @phpstan-type Binding stdClass&object{scope_mode: string, id: string, binding_key: string, revision: int, pool_id: string, meter_id: string, coverage_selector: string, scope_ref: string, sublimit_key: ?string, sublimit_minor: ?numeric-string, sublimit_calendar_ref: ?string, sublimit_calendar_version: ?string, sublimit_calendar_rules: ?string}
 * @phpstan-type Consent stdClass&object{id: string, consent_key: string, revision: int, bucket_key: string, overage_basis_ref: string, payer_ref: string, meter_id: string, cap_minor: numeric-string, calendar_ref: string, calendar_version: string, calendar_rules: string, price_ref: ?string, billing_route_version: ?string, unit: string, mode: string, agreement_ref: string, agreement_revision: string, component_ref: string, signer_ref: string, evidence_ref: string, evidence_digest: string, valid: string}
 * @phpstan-type Window stdClass&object{id: string, period_key: string, starts_at: string, ends_at: string, held: numeric-string, used: numeric-string}
 * @phpstan-type Table 'trf_meters'|'trf_pools'|'trf_pool_balances'|'trf_pool_bindings'|'trf_pool_binding_pools'|'trf_consents'|'trf_grants'|'trf_grant_freezes'|'trf_binding_windows'|'trf_consent_windows'|'trf_movements'|'trf_spaces'|'trf_assignments'
 */
final class QuotaStore
{
    public function connection(): PostgresConnection
    {
        return CentralConnection::database();
    }

    /**
     * @template T
     *
     * @param  Closure(PostgresConnection): T  $read
     * @return T
     */
    public function snapshot(Closure $read): mixed
    {
        $database = CentralConnection::database(direct: true);
        if ($database->transactionLevel() > 0) {
            if ($database->scalar('SHOW transaction_isolation', [], false) !== 'repeatable read'
                || $database->scalar('SHOW transaction_read_only', [], false) !== 'on') {
                throw new LogicException('Quota snapshots require a repeatable-read, read-only transaction.');
            }

            return $read($database);
        }

        return $database->transaction(static function () use ($database, $read) {
            $database->statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ READ ONLY');

            return $read($database);
        });
    }

    /** @param Table $table */
    public function query(PostgresConnection $database, string $table, string $space): Builder
    {
        return $database->table($table)->useWritePdo()->where('space_id', Ref::normalizeId($space));
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @param  Table  $table
     */
    public function insert(PostgresConnection $database, string $table, array $rows, bool $ignoreConflicts = false): void
    {
        foreach (array_chunk($rows, 500) as $chunk) {
            if ($ignoreConflicts) {
                $database->table($table)->insertOrIgnore($chunk);
            } else {
                $database->table($table)->insert($chunk);
            }
        }
    }

    /**
     * @param  list<string>  $poolIds
     * @return array<string, Balance>
     */
    public function lockPools(PostgresConnection $database, string $space, array $poolIds): array
    {
        $sorted = LockOrder::sortIds($poolIds);
        if ($sorted === []) {
            return [];
        }

        $this->query($database, 'trf_pools', $space)->whereIn('id', $sorted)
            ->orderBy('id')->lock('for no key update')->get(['id']);

        /** @var array<string, Balance> */
        return $this->query($database, 'trf_pool_balances', $space)
            ->whereIn('pool_id', $sorted)->orderBy('pool_id')->lock('for no key update')->get()->keyBy('pool_id')->all();
    }

    /** @return Balance|null */
    public function balance(PostgresConnection $database, string $space, string $poolId): ?stdClass
    {
        /** @var Balance|null */
        return $this->query($database, 'trf_pool_balances', $space)->where('pool_id', $poolId)->first();
    }

    /** @return Grant|null */
    public function lockGrant(PostgresConnection $database, string $space, string $poolId, string $grantId): ?stdClass
    {
        /** @var Grant|null */
        return $this->query($database, 'trf_grants', $space)->where('pool_id', $poolId)->where('id', $grantId)
            ->lock('for no key update')->first();
    }

    /**
     * @param  list<string>  $onlyIds
     * @return list<Grant>
     */
    public function activeGrants(
        PostgresConnection $database,
        string $space,
        string $poolId,
        DateTimeImmutable $at,
        bool $lock = false,
        array $onlyIds = [],
    ): array {
        $timestamp = CatalogStore::timestamp($at);
        $query = $this->query($database, 'trf_grants', $space)->where('pool_id', $poolId)
            ->where('starts_at', '<=', $timestamp)
            ->where(fn (Builder $q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', $timestamp))
            ->where(fn (Builder $q) => $q->whereNull('voided_at')->orWhere('voided_at', '>', $timestamp));
        if ($onlyIds !== []) {
            $query->whereRaw('id = ANY (?::uuid[])', ['{'.implode(',', $onlyIds).'}']);
        }
        if ($lock) {
            // Physical locking order is independent of the contract's depletion order.
            (clone $query)->orderBy('id')->lock('for no key update')->get(['id']);
        }

        /** @var list<Grant> */
        return $query->orderBy('priority')->orderByRaw('expires_at ASC NULLS LAST')->orderBy('created_at')->orderBy('id')->get()->all();
    }

    /**
     * Lock and return active grants across multiple pools in D6 physical order (ORDER BY id ASC),
     * then return them grouped by pool_id in contract depletion order.
     *
     * @param  list<string>  $poolIds
     * @return array<string, list<Grant>>
     */
    public function activeGrantsForPools(
        PostgresConnection $database,
        string $space,
        array $poolIds,
        DateTimeImmutable $at,
        bool $lock = false,
    ): array {
        $sortedPools = LockOrder::sortIds($poolIds);
        if ($sortedPools === []) {
            return [];
        }
        $timestamp = CatalogStore::timestamp($at);
        $query = $this->query($database, 'trf_grants', $space)
            ->whereIn('pool_id', $sortedPools)
            ->where('starts_at', '<=', $timestamp)
            ->where(fn (Builder $q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', $timestamp))
            ->where(fn (Builder $q) => $q->whereNull('voided_at')->orWhere('voided_at', '>', $timestamp));
        if ($lock) {
            (clone $query)->orderBy('id')->lock('for no key update')->get(['id']);
        }

        /** @var list<Grant> $rows */
        $rows = $query->orderBy('priority')->orderByRaw('expires_at ASC NULLS LAST')->orderBy('created_at')->orderBy('id')->get()->all();
        $grouped = [];
        foreach ($rows as $row) {
            $grouped[$row->pool_id][] = $row;
        }

        return $grouped;
    }

    /**
     * @param  Grant  $grant
     * @return numeric-string
     */
    public static function free(stdClass $grant): string
    {
        $committed = bcadd(bcadd(bcadd($grant->held, $grant->used, 0), $grant->expired, 0), $grant->frozen ?? '0', 0);

        return bcsub($grant->granted, $committed, 0);
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @return array<string, mixed>
     */
    public static function row(string $space, array $attributes): array
    {
        return ['space_id' => Ref::normalizeId($space), 'id' => (string) Str::uuid()] + $attributes;
    }

    /**
     * @param array{space_id: string, effect_key: string, kind: string, source_ref: string, pool_id: string, grant_id?: string,
     *     transfer_ref?: string, delta_granted?: string, delta_expired?: string, delta_frozen?: string, effective_at: string} $row
     */
    public function movement(PostgresConnection $database, array $row): void
    {
        $database->table('trf_movements')->insert($row);
    }

    public function policyAt(Builder $query, DateTimeImmutable $at, int $knownEpoch): Builder
    {
        return $query->whereRaw('valid @> ?::timestamptz AND known @> ?::bigint', [CatalogStore::timestamp($at), $knownEpoch]);
    }

    public function policyEpoch(PostgresConnection $database, string $space, bool $lock = false): int
    {
        $query = $database->table('trf_spaces')->useWritePdo()->where('id', Ref::normalizeId($space));
        if ($lock) {
            $query->lock('for share');
        }
        /** @var int|string|null $epoch */
        $epoch = $query->first(['policy_epoch'])->policy_epoch ?? null;

        return (int) ($epoch ?? throw new LogicException('Tariffler space unavailable.'));
    }

    public static function calendar(?string $ref, ?string $version, ?string $rules): FundingCalendar
    {
        $reference = Ref::fromKey($ref) ?? throw new LogicException('Missing calendar reference.');
        /** @var stdClass&object{timezone: string, anchor_day: int, anchor_time: string, dst_policy: string, cadence?: string, anchor_month?: int, week_start?: int, annual_key_version?: int} $rules */
        $rules = CanonicalJson::decodeStoredObject($rules ?? throw new LogicException('Missing calendar rules.'));
        if ($rules->dst_policy !== FundingCalendar::DST_POLICY) {
            throw new LogicException('Unsupported funding calendar DST policy.');
        }

        return new FundingCalendar(
            $reference,
            $version ?? throw new LogicException('Missing calendar version.'),
            $rules->timezone,
            $rules->anchor_day,
            $rules->anchor_time,
            $rules->cadence ?? 'monthly',
            $rules->anchor_month ?? null,
            $rules->week_start ?? 1,
            legacyAnnualKey: ! isset($rules->annual_key_version),
        );
    }

    /**
     * @param  array{key: string, start: DateTimeImmutable, end: DateTimeImmutable}  $period
     * @param  Window  $window
     */
    public static function verifyPeriod(array $period, stdClass $window): void
    {
        if (new DateTimeImmutable($window->starts_at) != $period['start'] || new DateTimeImmutable($window->ends_at) != $period['end']) {
            throw new LogicException('The calendar changed the boundaries of an existing quota window.');
        }
    }
}
