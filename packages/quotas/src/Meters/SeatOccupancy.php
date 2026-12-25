<?php

declare(strict_types=1);

namespace Tariffler\Quotas\Meters;

use DateTimeImmutable;
use Illuminate\Database\PostgresConnection;
use Illuminate\Support\Str;
use InvalidArgumentException;
use stdClass;
use Tariffler\Core\Contracts\AuthorityVerifier;
use Tariffler\Core\Data\AccessQuery;
use Tariffler\Core\Data\CanonicalJson;
use Tariffler\Core\Data\CommandEffect;
use Tariffler\Core\Data\CommandIdentity;
use Tariffler\Core\Data\CommandReceipt;
use Tariffler\Core\Data\Ref;
use Tariffler\Core\Storage\CatalogStore;
use Tariffler\Core\Storage\CommandJournal;
use Tariffler\Quotas\Enums\PoolMode;
use Tariffler\Quotas\Storage\QuotaStore;
use Tariffler\Quotas\Storage\UsageStore;

final readonly class SeatOccupancy
{
    public const string ACQUIRE = 'acquire_seat';

    public const string RELEASE = 'release_seat';

    /** @var list<string> */
    public const array UNITS = ['member', 'session', 'device'];

    public function __construct(
        private UsageStore $usage,
        private QuotaStore $quotas,
        private AuthorityVerifier $verifier,
    ) {}

    /** @return array<string, mixed> */
    public static function input(AccessQuery $query, string $pool, ?string $seat = null): array
    {
        return UsageStore::context($query) + ['pool_id' => UsageStore::uuid($pool), 'seat_id' => $seat === null ? null : UsageStore::uuid($seat)];
    }

    public function acquireSeat(CommandIdentity $identity, AccessQuery $query, string $pool): CommandReceipt
    {
        return $this->change($identity, $query, UsageStore::uuid($pool), null);
    }

    public function releaseSeat(CommandIdentity $identity, AccessQuery $query, string $pool, string $seat): CommandReceipt
    {
        return $this->change($identity, $query, UsageStore::uuid($pool), UsageStore::uuid($seat));
    }

    /**
     * Pure calculation of occupied and free seats at observation boundary $at without DB, clock, or mutations.
     *
     * Deduplicates duplicate deliveries of the same active binding and multiple tabs sharing one occupancy
     * unit (e.g. session_id or device_id). Excludes expired/released, not-yet-active, and foreign rows.
     * When $allocations is null (assignment source missing), returns status='source_unavailable' with null
     * counts instead of guessing zero.
     *
     * @param  list<array{
     *     id: string,
     *     space_id?: ?string,
     *     pool_id: string,
     *     member_ref?: ?string,
     *     session_id?: ?string,
     *     device_id?: ?string,
     *     tab_id?: ?string,
     *     acquired_at?: DateTimeImmutable|string|null,
     *     released_at?: DateTimeImmutable|string|null,
     *     expires_at?: DateTimeImmutable|string|null
     * }>|null  $allocations
     * @return array{
     *     status: 'known'|'source_unavailable',
     *     unit: string,
     *     pool_id: string,
     *     limit: ?int,
     *     occupied: ?int,
     *     available: ?int,
     *     over_limit: ?bool,
     *     active_seat_ids: list<string>,
     *     active_units: list<string>,
     *     ignored: array{duplicate: int, expired: int, foreign: int, inactive: int}
     * }
     */
    public static function countPure(
        ?int $limit,
        ?array $allocations,
        DateTimeImmutable $at,
        string $poolId,
        string $unit = 'member',
        ?string $spaceId = null,
    ): array {
        if (! in_array($unit, self::UNITS, true)) {
            throw new InvalidArgumentException("Unsupported seat occupancy unit [$unit].");
        }
        if ($limit !== null && $limit < 0) {
            throw new InvalidArgumentException('Seat limit cannot be negative.');
        }

        $normalizedPool = Ref::normalizeId(trim($poolId));
        if ($normalizedPool === '') {
            throw new InvalidArgumentException('Seat occupancy calculation requires a non-empty pool_id.');
        }
        $normalizedSpace = $spaceId !== null ? Ref::normalizeId(trim($spaceId)) : null;

        if ($allocations === null) {
            return [
                'status' => 'source_unavailable',
                'unit' => $unit,
                'pool_id' => $normalizedPool,
                'limit' => $limit,
                'occupied' => null,
                'available' => null,
                'over_limit' => null,
                'active_seat_ids' => [],
                'active_units' => [],
                'ignored' => [
                    'duplicate' => 0,
                    'expired' => 0,
                    'foreign' => 0,
                    'inactive' => 0,
                ],
            ];
        }

        /** @var array<string, array{id: string, acquired_at: ?DateTimeImmutable}> $activeByUnit */
        $activeByUnit = [];
        $ignored = [
            'duplicate' => 0,
            'expired' => 0,
            'foreign' => 0,
            'inactive' => 0,
        ];

        foreach ($allocations as $row) {
            $rowId = Ref::normalizeId(trim($row['id']));
            if ($rowId === '') {
                throw new InvalidArgumentException('Seat allocation row requires a non-empty [id].');
            }
            $rowPool = Ref::normalizeId(trim($row['pool_id']));
            $rowSpace = isset($row['space_id']) && $row['space_id'] !== '' ? Ref::normalizeId(trim($row['space_id'])) : null;

            if ($rowPool !== $normalizedPool || ($normalizedSpace !== null && $rowSpace !== null && $rowSpace !== $normalizedSpace)) {
                $ignored['foreign']++;

                continue;
            }
            if ($normalizedSpace !== null && $rowSpace === null) {
                throw new InvalidArgumentException("Seat allocation [$rowId] is missing [space_id] required for scoped occupancy check.");
            }

            $acquiredAt = self::parseBoundary($row['acquired_at'] ?? null, 'acquired_at');
            $releasedAt = self::parseBoundary($row['released_at'] ?? null, 'released_at');
            $expiresAt = self::parseBoundary($row['expires_at'] ?? null, 'expires_at');

            if ($acquiredAt !== null && $acquiredAt > $at) {
                $ignored['inactive']++;

                continue;
            }
            if (($releasedAt !== null && $releasedAt <= $at) || ($expiresAt !== null && $expiresAt <= $at)) {
                $ignored['expired']++;

                continue;
            }

            $unitKey = self::resolveUnitKey($row, $unit, $rowId);
            if (array_key_exists($unitKey, $activeByUnit)) {
                $ignored['duplicate']++;
                $current = $activeByUnit[$unitKey];
                if (self::isPreferredActiveBinding($rowId, $acquiredAt, $current['id'], $current['acquired_at'])) {
                    $activeByUnit[$unitKey] = ['id' => $rowId, 'acquired_at' => $acquiredAt];
                }

                continue;
            }

            $activeByUnit[$unitKey] = ['id' => $rowId, 'acquired_at' => $acquiredAt];
        }

        $activeUnits = array_keys($activeByUnit);
        sort($activeUnits, SORT_STRING);
        $activeSeatIds = [];
        foreach ($activeUnits as $activeUnit) {
            $activeSeatIds[] = $activeByUnit[$activeUnit]['id'];
        }
        $occupied = count($activeByUnit);

        return [
            'status' => 'known',
            'unit' => $unit,
            'pool_id' => $normalizedPool,
            'limit' => $limit,
            'occupied' => $occupied,
            'available' => $limit === null ? null : max(0, $limit - $occupied),
            'over_limit' => $limit === null ? null : $occupied > $limit,
            'active_seat_ids' => $activeSeatIds,
            'active_units' => $activeUnits,
            'ignored' => $ignored,
        ];
    }

    /**
     * Read-only seat occupancy snapshot from PostgreSQL at boundary $at.
     * Never creates leases, holds, or movements.
     *
     * @return array{
     *     status: 'known'|'source_unavailable',
     *     unit: string,
     *     pool_id: string,
     *     limit: ?int,
     *     occupied: ?int,
     *     available: ?int,
     *     over_limit: ?bool,
     *     active_seat_ids: list<string>,
     *     active_units: list<string>,
     *     ignored: array{duplicate: int, expired: int, foreign: int, inactive: int}
     * }
     */
    public function readSnapshot(
        PostgresConnection $db,
        string $spaceId,
        string $poolId,
        DateTimeImmutable $at,
        string $unit = 'member',
    ): array {
        $space = UsageStore::uuid($spaceId);
        $pool = UsageStore::uuid($poolId);

        /** @var (stdClass&object{mode: string, granted: ?string})|null $balance */
        $balance = $this->quotas->query($db, 'trf_pool_balances', $space)
            ->useWritePdo()
            ->where('pool_id', $pool)
            ->first(['mode', 'granted']);
        if ($balance === null || $balance->mode !== PoolMode::Seats->value || $balance->granted === null) {
            return self::countPure(null, null, $at, $pool, $unit, $space);
        }

        if (! is_numeric($balance->granted) || str_contains($balance->granted, '.') || bccomp($balance->granted, '0', 0) < 0 || bccomp($balance->granted, (string) PHP_INT_MAX, 0) > 0) {
            throw new InvalidArgumentException("Seat pool [$pool] granted limit [{$balance->granted}] exceeds integer range.");
        }
        $limit = (int) $balance->granted;

        /** @var list<stdClass&object{space_id: string, id: string, pool_id: string, member_ref: string, acquired_at: string, released_at: ?string}> $rows */
        $rows = $this->usage->table($db, 'trf_seat_allocations', $space)
            ->useWritePdo()
            ->where('pool_id', $pool)
            ->orderBy('acquired_at')
            ->orderBy('id')
            ->get(['space_id', 'id', 'pool_id', 'member_ref', 'acquired_at', 'released_at'])
            ->all();

        $allocations = [];
        foreach ($rows as $row) {
            $allocations[] = [
                'id' => $row->id,
                'space_id' => $row->space_id,
                'pool_id' => $row->pool_id,
                'member_ref' => $row->member_ref,
                'acquired_at' => $row->acquired_at,
                'released_at' => $row->released_at,
            ];
        }

        return self::countPure($limit, $allocations, $at, $pool, $unit, $space);
    }

    /**
     * @param  array{
     *     id: string,
     *     space_id?: ?string,
     *     pool_id: string,
     *     member_ref?: ?string,
     *     session_id?: ?string,
     *     device_id?: ?string,
     *     tab_id?: ?string,
     *     acquired_at?: DateTimeImmutable|string|null,
     *     released_at?: DateTimeImmutable|string|null,
     *     expires_at?: DateTimeImmutable|string|null
     * }  $row
     */
    private static function resolveUnitKey(array $row, string $unit, string $rowId): string
    {
        $field = match ($unit) {
            'session' => 'session_id',
            'device' => 'device_id',
            default => 'member_ref',
        };
        $value = $row[$field] ?? null;
        if (! is_string($value) || trim($value) === '') {
            throw new InvalidArgumentException("Seat allocation [$rowId] requires non-empty [$field] for unit [$unit].");
        }

        return $unit.':'.trim($value);
    }

    private static function parseBoundary(DateTimeImmutable|string|null $value, string $field): ?DateTimeImmutable
    {
        if ($value === null) {
            return null;
        }
        if ($value instanceof DateTimeImmutable) {
            return $value;
        }
        $trimmed = trim($value);
        if ($trimmed === '') {
            throw new InvalidArgumentException("Seat allocation [$field] cannot be an empty string.");
        }

        return new DateTimeImmutable($trimmed);
    }

    private static function isPreferredActiveBinding(
        string $candidateId,
        ?DateTimeImmutable $candidateAt,
        string $currentId,
        ?DateTimeImmutable $currentAt,
    ): bool {
        if ($candidateAt !== null && $currentAt !== null) {
            if ($candidateAt < $currentAt) {
                return true;
            }
            if ($candidateAt > $currentAt) {
                return false;
            }
        } elseif ($candidateAt !== null) {
            return true;
        } elseif ($currentAt !== null) {
            return false;
        }

        return strcmp($candidateId, $currentId) < 0;
    }

    private function change(CommandIdentity $identity, AccessQuery $query, string $pool, ?string $seat): CommandReceipt
    {
        $action = $seat === null ? self::ACQUIRE : self::RELEASE;
        $proof = $this->usage->authorizeRevision($this->verifier, $identity, $query, $action, self::input($query, $pool, $seat));
        if ($proof instanceof CommandReceipt) {
            return $proof;
        }

        return $this->usage->runRevision(
            $identity, $query, $proof, static function (): void {},
            fn (PostgresConnection $db): CommandEffect => $this->changeLocked($db, $identity, $query, $pool, $seat),
        );
    }

    private function changeLocked(
        PostgresConnection $db, CommandIdentity $identity, AccessQuery $query, string $pool, ?string $seat,
    ): CommandEffect {
        $space = $identity->space->externalId;
        $balance = $this->quotas->lockPools($db, $space, [$pool])[$pool] ?? null;
        if ($balance === null || $balance->mode !== PoolMode::Seats->value || $balance->granted === null) {
            return UsageStore::reject('seat_pool_unavailable');
        }
        $allocations = $this->usage->table($db, 'trf_seat_allocations', $space)->where('pool_id', $pool);
        $member = $query->beneficiary->key();
        $at = CatalogStore::timestamp(CommandJournal::now($db));
        if ($seat === null) {
            /** @var object{id: string, acquired_at: string}|null $active */
            $active = (clone $allocations)->where('member_ref', $member)->whereNull('released_at')->first();
            if ($active !== null) {
                return new CommandEffect(ref: $active->id, body: ['acquired_at' => CatalogStore::timestamp(new DateTimeImmutable($active->acquired_at))]);
            }
            if (bccomp(bcadd($balance->used, $balance->held, 0), $balance->granted, 0) >= 0) {
                return UsageStore::reject('seat_capacity_exhausted');
            }
            $seat = (string) Str::uuid();
            $db->table('trf_seat_allocations')->insert([
                'space_id' => $space, 'id' => $seat,
                'pool_id' => $pool, 'member_ref' => $member, 'acquired_at' => $at, 'acquire_key' => $identity->operationKey,
            ]);
            $this->movement($db, $identity, $pool, $seat, $at, 1);

            return new CommandEffect(ref: $seat, body: ['acquired_at' => $at]);
        }
        $allocation = $allocations->where('id', $seat)->where('member_ref', $member);
        /** @var object{released_at: ?string}|null $existing */
        $existing = $allocation->first();
        if ($existing === null) {
            return UsageStore::reject('seat_unavailable');
        }
        if ($existing->released_at !== null) {
            return new CommandEffect(ref: $seat, body: ['released_at' => CatalogStore::timestamp(new DateTimeImmutable($existing->released_at))]);
        }
        $allocation->update(['released_at' => $at, 'release_key' => $identity->operationKey]);
        $this->movement($db, $identity, $pool, $seat, $at, -1);

        return new CommandEffect(ref: $seat, body: ['released_at' => $at]);
    }

    private function movement(PostgresConnection $db, CommandIdentity $identity, string $pool, string $seat, string $at, int $delta): void
    {
        $space = $identity->space->externalId;
        $db->table('trf_movements')->insert([
            'space_id' => $space, 'effect_key' => CanonicalJson::commandDigest([$identity->kind, $seat]),
            'kind' => $identity->kind, 'source_ref' => $identity->source->key(), 'pool_id' => $pool,
            'seat_id' => $seat, 'delta_used' => $delta, 'effective_at' => $at,
        ]);
        $this->quotas->query($db, 'trf_pool_balances', $space)->where('pool_id', $pool)
            ->increment('used', $delta);
    }
}
