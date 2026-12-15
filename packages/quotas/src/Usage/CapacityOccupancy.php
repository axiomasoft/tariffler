<?php

declare(strict_types=1);

namespace Tariffler\Quotas\Usage;

use Illuminate\Database\PostgresConnection;
use Illuminate\Support\Str;
use InvalidArgumentException;
use stdClass;
use Tariffler\Core\Data\CommandEffect;
use Tariffler\Core\Data\CommandIdentity;
use Tariffler\Core\Data\Ref;
use Tariffler\Core\Storage\CatalogStore;
use Tariffler\Core\Storage\CommandJournal;
use Tariffler\Quotas\Data\CapacityHoldReceipt;
use Tariffler\Quotas\Enums\PoolMode;
use Tariffler\Quotas\Funding\MinorUnits;
use Tariffler\Quotas\Storage\QuotaStore;
use Tariffler\Quotas\Storage\UsageStore;

final readonly class CapacityOccupancy
{
    public const string RESERVE = 'reserve_capacity';

    public const string RELEASE = 'release_capacity';

    public function __construct(private CommandJournal $journal, private QuotaStore $quotas) {}

    /** @return array{pool_id: string, holder_ref: Ref, delta_minor: numeric-string} */
    public static function reserveInput(string $poolId, Ref $holderRef, string $deltaMinor): array
    {
        $amount = MinorUnits::validate($deltaMinor);
        if ($amount === '0') {
            throw new InvalidArgumentException('A capacity hold must have a positive amount.');
        }

        return ['pool_id' => UsageStore::uuid($poolId), 'holder_ref' => $holderRef, 'delta_minor' => $amount];
    }

    /** @return array{pool_id: string, holder_ref: Ref, hold_id: string, expected_version: int} */
    public static function releaseInput(string $poolId, Ref $holderRef, string $holdId, int $expectedVersion): array
    {
        if ($expectedVersion < 1) {
            throw new InvalidArgumentException('A capacity release requires a positive version.');
        }

        return ['pool_id' => UsageStore::uuid($poolId), 'holder_ref' => $holderRef, 'hold_id' => UsageStore::uuid($holdId), 'expected_version' => $expectedVersion];
    }

    public function reserveCapacity(CommandIdentity $identity, string $poolId, Ref $holderRef, string $deltaMinor): CapacityHoldReceipt
    {
        $input = self::reserveInput($poolId, $holderRef, $deltaMinor);
        self::matchInput($identity, self::RESERVE, $input);

        return new CapacityHoldReceipt($this->journal->run($identity, function (PostgresConnection $db) use ($identity, $input): CommandEffect {
            $space = $identity->space->externalId;
            $pool = $input['pool_id'];
            $amount = $input['delta_minor'];
            $balance = $this->quotas->lockPools($db, $space, [$pool])[$pool] ?? null;
            if ($balance === null || $balance->mode !== PoolMode::Capacity->value || $balance->granted === null) {
                return UsageStore::reject('capacity_pool_unavailable');
            }
            $key = ['space_id' => $space, 'pool_id' => $pool, 'holder_ref' => $input['holder_ref']->key(), 'operation_key' => $identity->operationKey];
            /** @var (stdClass&object{id: string, amount_minor: string})|null $previous */
            $previous = $db->table('trf_capacity_holds')->where($key)->first();
            if ($previous !== null) {
                return $previous->amount_minor === $amount ? self::held($previous->id) : UsageStore::reject('conflict');
            }
            $used = bcadd($balance->used, $amount, 0);
            if (bccomp(bcadd($balance->held, $used, 0), $balance->granted, 0) > 0) {
                return UsageStore::reject('capacity_exhausted');
            }
            $id = (string) Str::uuid();
            $db->table('trf_capacity_holds')->insert($key + ['id' => $id, 'state' => 'held', 'amount_minor' => $amount]);
            $this->post($db, $identity, $pool, $id, $used, $amount);

            return self::held($id);
        }));
    }

    public function releaseCapacity(CommandIdentity $identity, string $poolId, Ref $holderRef, string $holdId, int $expectedVersion): CapacityHoldReceipt
    {
        $input = self::releaseInput($poolId, $holderRef, $holdId, $expectedVersion);
        self::matchInput($identity, self::RELEASE, $input);

        return new CapacityHoldReceipt($this->journal->run($identity, function (PostgresConnection $db) use ($identity, $input): CommandEffect {
            $space = $identity->space->externalId;
            $pool = $input['pool_id'];
            $balance = $this->quotas->lockPools($db, $space, [$pool])[$pool] ?? null;
            $row = $db->table('trf_capacity_holds')->where(['space_id' => $space, 'pool_id' => $pool,
                'id' => $input['hold_id'], 'holder_ref' => $input['holder_ref']->key()]);
            /** @var (stdClass&object{version: int, state: string, amount_minor: numeric-string, released_operation_key: ?string})|null $hold */
            $hold = (clone $row)->lock('for no key update')->first();
            if ($balance === null || $hold === null || $balance->mode !== PoolMode::Capacity->value) {
                return UsageStore::reject('capacity_hold_unavailable');
            }
            $released = new CommandEffect(ref: $input['hold_id'], body: ['state' => 'released', 'version' => $input['expected_version'] + 1]);
            if ($hold->state === 'released' && $hold->released_operation_key === $identity->operationKey && $hold->version === $input['expected_version'] + 1) {
                return $released;
            }
            if ($hold->state !== 'held' || $hold->version !== $input['expected_version']) {
                return UsageStore::reject('stale');
            }
            $row->update(['state' => 'released', 'version' => $hold->version + 1, 'released_operation_key' => $identity->operationKey,
                'released_at' => CatalogStore::timestamp(CommandJournal::now($db))]);
            $this->post($db, $identity, $pool, $input['hold_id'], bcsub($balance->used, $hold->amount_minor, 0), '-'.$hold->amount_minor);

            return $released;
        }));
    }

    private static function held(string $id): CommandEffect
    {
        return new CommandEffect(ref: $id, body: ['state' => 'held', 'version' => 1]);
    }

    /** @param array<string,mixed> $input */
    private static function matchInput(CommandIdentity $identity, string $action, array $input): void
    {
        $expected = CommandIdentity::fromPayload($identity->space, $identity->source, $action, $identity->operationKey, $input);
        if ($identity->kind !== $action || $identity->inputDigest !== $expected->inputDigest || mb_strlen($identity->operationKey) > 191) {
            throw new InvalidArgumentException('Capacity commands require the identity of their exact payload.');
        }
    }

    private function post(PostgresConnection $db, CommandIdentity $identity, string $pool, string $hold, string $used, string $delta): void
    {
        $key = ['space_id' => $identity->space->externalId, 'pool_id' => $pool];
        $db->table('trf_pool_balances')->where($key)->update(['used' => $used]);
        $db->table('trf_movements')->insert($key + ['effect_key' => $identity->kind.':'.$hold, 'kind' => $identity->kind,
            'source_ref' => $identity->source->key(), 'delta_used' => $delta]);
    }
}
