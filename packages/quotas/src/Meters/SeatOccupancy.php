<?php

declare(strict_types=1);

namespace Tariffler\Quotas\Meters;

use DateTimeImmutable;
use Illuminate\Database\PostgresConnection;
use Illuminate\Support\Str;
use Tariffler\Core\Contracts\AuthorityVerifier;
use Tariffler\Core\Data\AccessQuery;
use Tariffler\Core\Data\CanonicalJson;
use Tariffler\Core\Data\CommandEffect;
use Tariffler\Core\Data\CommandIdentity;
use Tariffler\Core\Data\CommandReceipt;
use Tariffler\Core\Storage\CatalogStore;
use Tariffler\Core\Storage\CommandJournal;
use Tariffler\Quotas\Enums\PoolMode;
use Tariffler\Quotas\Storage\QuotaStore;
use Tariffler\Quotas\Storage\UsageStore;

final readonly class SeatOccupancy
{
    public const string ACQUIRE = 'acquire_seat';

    public const string RELEASE = 'release_seat';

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
