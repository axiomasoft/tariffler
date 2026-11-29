<?php

declare(strict_types=1);

namespace Tariffler\Quotas\Funding;

use DateTimeImmutable;
use Illuminate\Database\PostgresConnection;
use Illuminate\Support\Str;
use InvalidArgumentException;
use LogicException;
use stdClass;
use Tariffler\Core\Catalog\CatalogRejection;
use Tariffler\Core\Data\AdminProof;
use Tariffler\Core\Data\CanonicalJson;
use Tariffler\Core\Data\CommandEffect;
use Tariffler\Core\Data\CommandIdentity;
use Tariffler\Core\Data\CommandReceipt;
use Tariffler\Core\Data\Ref;
use Tariffler\Core\Enums\CommandResultCode;
use Tariffler\Core\Storage\CatalogStore;
use Tariffler\Core\Storage\CommandJournal;
use Tariffler\Quotas\Enums\PoolMode;
use Tariffler\Quotas\Storage\QuotaStore;

/**
 * @phpstan-import-type Balance from QuotaStore
 * @phpstan-import-type Grant from QuotaStore
 * @phpstan-import-type Binding from QuotaStore
 * @phpstan-import-type Window from QuotaStore
 *
 * @phpstan-type Issue array{occurrence: string, beneficiary_ref: string, agreement_revision: string, initial_minor: numeric-string, starts_at: string, expires_at: ?string, funding_evidence: string, schedule_ref: ?string, priority: int, replaced_grant_id: ?string, amendment_ref: ?string}
 */
final readonly class GrantLedger
{
    public const string ISSUE_GRANT = 'issue_grant';

    public const string VOID_GRANT = 'void_grant';

    public const string EXPIRE_GRANT = 'expire_grant';

    public const string TRANSFER_GRANT = 'transfer_grant';

    public function __construct(private QuotaStore $store, private CommandJournal $journal) {}

    public function issueGrant(
        AdminProof $proof, string $occurrence, Ref $beneficiary, string $agreementRevision, string $quantity,
        DateTimeImmutable $startsAt, ?DateTimeImmutable $expiresAt, Ref $evidence, ?Ref $schedule = null, int $priority = 0,
        ?string $replacedGrantId = null, ?string $amendmentRef = null,
    ): CommandReceipt {
        $input = self::issueInput($occurrence, $beneficiary, $agreementRevision, $quantity, $startsAt, $expiresAt,
            $evidence, $schedule, $priority, $replacedGrantId, $amendmentRef);
        $space = $proof->spaceId;
        $pool = self::uuid($proof->resource);

        return $this->command($proof, self::ISSUE_GRANT, $input, function (PostgresConnection $db) use ($proof, $space, $pool, $input): CommandEffect {
            $balance = $this->store->lockPools($db, $space, [$pool])[$pool] ?? null;
            if ($balance === null || $balance->mode !== PoolMode::FiniteGrants->value || $balance->granted === null) {
                return self::reject('finite_pool_unavailable');
            }

            return $this->issue($db, $proof, $balance, $input);
        });
    }

    /**
     * @param  Balance  $balance
     * @param  Issue  $input
     */
    private function issue(PostgresConnection $db, AdminProof $proof, stdClass $balance, array $input): CommandEffect
    {
        $space = $proof->spaceId;
        $pool = $balance->pool_id;
        $grants = $this->store->query($db, 'trf_grants', $space);
        if ($input['replaced_grant_id'] !== null) {
            if ($this->store->lockGrant($db, $space, $pool, $input['replaced_grant_id']) === null) {
                return self::reject('replacement_grant_pool_mismatch');
            }
            /** @var string|null $replacement */
            $replacement = (clone $grants)->where('replaced_grant_id', $input['replaced_grant_id'])
                ->where('amendment_ref', $input['amendment_ref'])->value('id');
            if ($replacement !== null) {
                return new CommandEffect(ref: $replacement);
            }
        }

        $occurrenceKey = CanonicalJson::commandDigest([
            'pool_id' => $pool, 'beneficiary_ref' => $input['beneficiary_ref'], 'occurrence' => $input['occurrence'],
            'replaced_grant_id' => $input['replaced_grant_id'], 'amendment_ref' => $input['amendment_ref'],
        ]);
        /** @var string|null $existing */
        $existing = $grants->where('occurrence_key', $occurrenceKey)->value('id');
        if ($existing !== null) {
            return new CommandEffect(ref: $existing);
        }

        $quantity = $input['initial_minor'];
        $total = bcadd($balance->granted ?? throw new LogicException('A finite balance needs a granted quantity.'), $quantity, 0);
        if (strlen($total) > 38) {
            return self::reject('quantity_overflow');
        }
        $id = (string) Str::uuid();
        $row = $input;
        unset($row['occurrence']);
        $at = CatalogStore::timestamp(CommandJournal::now($db));
        $db->table('trf_grants')->insert($row + [
            'id' => $id, 'space_id' => $space, 'pool_id' => $pool, 'occurrence_key' => $occurrenceKey,
            'granted' => $quantity, 'created_at' => $at,
        ]);
        $this->store->movement($db, [
            'space_id' => $space, 'pool_id' => $pool, 'grant_id' => $id, 'effect_key' => 'grant_issue:'.$id, 'kind' => 'grant_issue',
            'source_ref' => $proof->source->key(), 'delta_granted' => $quantity, 'effective_at' => $input['starts_at'],
        ]);
        $this->store->query($db, 'trf_pool_balances', $space)->where('pool_id', $pool)->update(['granted' => $total]);

        return new CommandEffect(ref: $id);
    }

    public function voidGrant(AdminProof $proof, string $poolId, DateTimeImmutable $effectiveAt, string $reason, Ref $evidence): CommandReceipt
    {
        $input = self::voidInput($poolId, $effectiveAt, $reason, $evidence);
        $grantId = self::uuid($proof->resource);
        $space = $proof->spaceId;
        $pool = $input['pool_id'];

        return $this->command($proof, self::VOID_GRANT, $input, function (PostgresConnection $db) use (
            $proof, $space, $pool, $grantId, $effectiveAt, $input,
        ): CommandEffect {
            $balance = $this->store->lockPools($db, $space, [$pool])[$pool] ?? null;
            $grant = $balance === null ? null : $this->store->lockGrant($db, $space, $pool, $grantId);
            if ($grant === null) {
                return self::reject('grant_unavailable');
            }
            if ($grant->voided_at !== null) {
                return $effectiveAt == new DateTimeImmutable($grant->voided_at)
                    ? new CommandEffect(ref: $grantId) : self::reject('grant_already_voided');
            }
            if ($effectiveAt < new DateTimeImmutable($grant->starts_at)
                || ($grant->expires_at !== null && $effectiveAt >= new DateTimeImmutable($grant->expires_at))) {
                return self::reject('grant_inactive_at_void');
            }
            $source = $proof->source->key();
            $this->store->query($db, 'trf_grants', $space)->where('id', $grantId)->update([
                'voided_at' => $input['effective_at'], 'void_reason' => $input['reason'],
                'void_evidence_ref' => $input['evidence_ref'], 'void_source_ref' => $source,
            ]);
            if ($effectiveAt <= CommandJournal::now($db)) {
                $this->close($db, $space, $balance, $grant, 'grant_void', $source, $input['effective_at']);
            }

            return new CommandEffect(ref: $grantId);
        });
    }

    public function expireGrant(AdminProof $proof, string $poolId, DateTimeImmutable $asOf): CommandReceipt
    {
        $input = self::expiryInput($poolId, $asOf);
        $grantId = self::uuid($proof->resource);
        $space = $proof->spaceId;
        $pool = $input['pool_id'];

        return $this->command($proof, self::EXPIRE_GRANT, $input, function (PostgresConnection $db) use (
            $proof, $space, $pool, $grantId, $asOf,
        ): CommandEffect {
            $balance = $this->store->lockPools($db, $space, [$pool])[$pool] ?? null;
            $grant = $balance === null ? null : $this->store->lockGrant($db, $space, $pool, $grantId);
            if ($grant === null) {
                return self::reject('grant_unavailable');
            }
            $cutoff = $grant->voided_at ?? $grant->expires_at;
            if ($cutoff === null || $asOf < new DateTimeImmutable($cutoff)) {
                return self::reject('grant_not_due');
            }
            $kind = $grant->voided_at === null ? 'grant_expire' : 'grant_void';
            $this->close($db, $space, $balance, $grant, $kind, $grant->void_source_ref ?? $proof->source->key(), $cutoff);

            return new CommandEffect(ref: $grantId);
        });
    }

    /** @param list<string>|null $sourceGrantIds */
    public function transferGrant(
        AdminProof $proof, string $recipientPoolId, Ref $beneficiary, string $quantity, DateTimeImmutable $effectiveAt,
        ?array $sourceGrantIds = null,
    ): CommandReceipt {
        $input = self::transferInput($recipientPoolId, $beneficiary, $quantity, $effectiveAt, $sourceGrantIds);
        $donor = self::uuid($proof->resource);
        $recipient = $input['recipient_pool_id'];
        if ($donor === $recipient) {
            throw new InvalidArgumentException('A transfer requires two different pools.');
        }
        $space = $proof->spaceId;

        return $this->command($proof, self::TRANSFER_GRANT, $input, function (PostgresConnection $db) use (
            $proof, $space, $donor, $recipient, $effectiveAt, $input,
        ): CommandEffect {
            $pools = $this->store->lockPools($db, $space, [$donor, $recipient]);
            $from = $pools[$donor] ?? null;
            $to = $pools[$recipient] ?? null;
            if ($from === null || $to === null || $from->meter_id !== $to->meter_id
                || $from->mode !== PoolMode::FiniteGrants->value || $to->mode !== PoolMode::FiniteGrants->value) {
                return self::reject('transfer_pools_incompatible');
            }
            if ($effectiveAt > CommandJournal::now($db)) {
                return self::reject('transfer_not_due');
            }

            return $this->transfer($db, $proof, $from, $to, $effectiveAt, $input['beneficiary_ref'], $input['quantity'], $input['source_grant_ids']);
        });
    }

    /**
     * @param  Balance  $from
     * @param  Balance  $to
     * @param  list<string>  $sourceGrantIds
     * @param  numeric-string  $quantity
     */
    private function transfer(
        PostgresConnection $db, AdminProof $proof, stdClass $from, stdClass $to, DateTimeImmutable $at, string $beneficiary,
        string $quantity, array $sourceGrantIds,
    ): CommandEffect {
        $space = $proof->spaceId;
        $donor = $from->pool_id;
        $recipient = $to->pool_id;
        $available = $this->store->activeGrants($db, $space, $donor, $at, lock: true, onlyIds: $sourceGrantIds);
        if ($sourceGrantIds !== [] && count($sourceGrantIds) !== count($available)) {
            return self::reject('source_grant_unavailable');
        }
        $left = $quantity;
        $parts = [];
        foreach ($available as $grant) {
            $take = MinorUnits::min($left, QuotaStore::free($grant));
            if ($take !== '0') {
                $parts[] = [$grant, $take];
                $left = bcsub($left, $take, 0);
            }
            if ($left === '0') {
                break;
            }
        }
        if ($left !== '0') {
            return self::reject('insufficient_grants');
        }
        $donorTotal = bcsub($from->granted ?? throw new LogicException('Missing donor grant balance.'), $quantity, 0);
        $recipientTotal = bcadd($to->granted ?? throw new LogicException('Missing recipient grant balance.'), $quantity, 0);
        if (strlen($recipientTotal) > 38) {
            return self::reject('quantity_overflow');
        }

        $operation = CanonicalJson::commandDigest(['source' => $proof->source, 'kind' => self::TRANSFER_GRANT, 'operation' => $proof->operationKey]);
        $effective = CatalogStore::timestamp($at);
        $recorded = CatalogStore::timestamp(CommandJournal::now($db));
        $newGrants = [];
        $movements = [];
        $result = [];
        foreach ($parts as [$grant, $take]) {
            $id = (string) Str::uuid();
            $pair = CanonicalJson::commandDigest(['transfer' => $operation, 'source_grant' => $grant->id]);
            $newGrants[] = [
                'space_id' => $space, 'id' => $id, 'pool_id' => $recipient, 'occurrence_key' => 'transfer:'.$pair,
                'beneficiary_ref' => $beneficiary, 'agreement_revision' => $grant->agreement_revision,
                'schedule_ref' => $grant->schedule_ref, 'funding_evidence' => $grant->funding_evidence,
                'initial_minor' => $take, 'granted' => $take, 'priority' => $grant->priority,
                'starts_at' => $effective, 'expires_at' => $grant->expires_at, 'created_at' => $recorded,
            ];
            $base = ['space_id' => $space, 'transfer_ref' => $pair, 'source_ref' => $proof->source->key(), 'effective_at' => $effective];
            $movements[] = $base + [
                'effect_key' => 'transfer_out:'.$pair, 'kind' => 'transfer_out', 'pool_id' => $donor,
                'grant_id' => $grant->id, 'delta_granted' => bcsub('0', $take, 0),
            ];
            $movements[] = $base + [
                'effect_key' => 'transfer_in:'.$pair, 'kind' => 'transfer_in', 'pool_id' => $recipient,
                'grant_id' => $id, 'delta_granted' => $take,
            ];
            $this->store->query($db, 'trf_grants', $space)->where('id', $grant->id)
                ->update(['granted' => bcsub($grant->granted, $take, 0)]);
            $result[] = ['source_grant_id' => $grant->id, 'grant_id' => $id, 'quantity' => $take, 'transfer_ref' => $pair];
        }
        $this->store->insert($db, 'trf_grants', $newGrants);
        $this->store->insert($db, 'trf_movements', $movements);
        $balances = $this->store->query($db, 'trf_pool_balances', $space);
        (clone $balances)->where('pool_id', $donor)->update(['granted' => $donorTotal]);
        $balances->where('pool_id', $recipient)->update(['granted' => $recipientTotal]);

        return new CommandEffect(ref: $operation, body: ['parts' => $result]);
    }

    /**
     * A null eligible or available value is unlimited. The mode also distinguishes seat capacity from grants.
     *
     * @return array{mode: PoolMode, eligible: ?string, available: ?string, monthly_limit: ?string, monthly_remaining: ?string, binding_window_id: ?string}
     */
    public function remaining(string $space, string $poolId, DateTimeImmutable $at, ?string $bindingId = null): array
    {
        $pool = self::uuid($poolId);

        return $this->store->snapshot(function (PostgresConnection $db) use ($space, $pool, $at, $bindingId): array {
            $balance = $this->store->balance($db, $space, $pool) ?? throw new CatalogRejection('pool_unavailable');
            $mode = PoolMode::from($balance->mode);
            $eligible = match ($mode) {
                PoolMode::FiniteGrants => $this->eligible($db, $space, $pool, $at),
                PoolMode::Unlimited => null,
                PoolMode::Seats => bcsub($balance->granted ?? throw new LogicException('Missing seat capacity.'), bcadd($balance->held, $balance->used, 0), 0),
            };
            [$limit, $monthly, $windowId] = $bindingId === null
                ? [null, null, null] : $this->monthly($db, $space, $pool, self::uuid($bindingId), $at);

            return [
                'mode' => $mode, 'eligible' => $eligible,
                'available' => $eligible !== null && $monthly !== null ? MinorUnits::min($eligible, $monthly) : ($eligible ?? $monthly),
                'monthly_limit' => $limit, 'monthly_remaining' => $monthly, 'binding_window_id' => $windowId,
            ];
        });
    }

    /** @return numeric-string */
    private function eligible(PostgresConnection $db, string $space, string $pool, DateTimeImmutable $at): string
    {
        $grants = $this->store->activeGrants($db, $space, $pool, $at);
        $later = [];
        $movements = $this->store->query($db, 'trf_movements', $space)->where('pool_id', $pool)
            ->where('effective_at', '>', CatalogStore::timestamp($at))
            ->whereIn('kind', ['grant_void', 'grant_expire', 'transfer_out']);
        /** @var object{grant_id: string, delta_granted: numeric-string, delta_expired: numeric-string} $movement */
        foreach ($movements->cursor() as $movement) {
            $change = bcsub($movement->delta_expired, $movement->delta_granted, 0);
            $later[$movement->grant_id] = bcadd($later[$movement->grant_id] ?? '0', $change, 0);
        }
        $eligible = '0';
        foreach ($grants as $grant) {
            $eligible = bcadd($eligible, bcadd(QuotaStore::free($grant), $later[$grant->id] ?? '0', 0), 0);
        }

        return $eligible;
    }

    /** @return array{?numeric-string, ?numeric-string, ?string} */
    private function monthly(PostgresConnection $db, string $space, string $pool, string $bindingId, DateTimeImmutable $at): array
    {
        /** @var Binding|null $binding */
        $binding = $this->store->query($db, 'trf_pool_bindings', $space)->where('pool_id', $pool)->where('id', $bindingId)
            ->whereRaw('valid @> ?::timestamptz', [CatalogStore::timestamp($at)])->first();
        if ($binding === null) {
            throw new CatalogRejection('binding_unavailable');
        }
        if ($binding->sublimit_minor === null) {
            return [null, null, null];
        }

        $calendar = QuotaStore::calendar($binding->sublimit_calendar_ref, $binding->sublimit_calendar_version, $binding->sublimit_calendar_rules);
        $period = $calendar->period($at);
        /** @var Window|null $window */
        $window = $this->store->query($db, 'trf_binding_windows', $space)->where('pool_id', $pool)
            ->where('sublimit_key', $binding->sublimit_key)->where('period_key', $period['key'])->first();
        $limit = $binding->sublimit_minor;
        if ($window === null) {
            return [$limit, $limit, null];
        }
        QuotaStore::verifyPeriod($period, $window);

        return [$limit, MinorUnits::max('0', bcsub($limit, bcadd($window->held, $window->used, 0), 0)), $window->id];
    }

    /**
     * @param  Balance  $balance
     * @param  Grant  $grant
     */
    private function close(
        PostgresConnection $db, string $space, stdClass $balance, stdClass $grant, string $kind, string $source, string $effective,
    ): void {
        $effect = $kind.':'.$grant->id;
        if ($this->store->query($db, 'trf_movements', $space)->where('effect_key', $effect)->exists()) {
            return;
        }
        $free = QuotaStore::free($grant);
        $this->store->movement($db, [
            'space_id' => $space, 'pool_id' => $grant->pool_id, 'grant_id' => $grant->id, 'source_ref' => $source,
            'kind' => $kind, 'effect_key' => $effect, 'delta_expired' => $free, 'effective_at' => $effective,
        ]);
        $this->store->query($db, 'trf_grants', $space)->where('id', $grant->id)->update(['expired' => bcadd($grant->expired, $free, 0)]);
        $this->store->query($db, 'trf_pool_balances', $space)->where('pool_id', $grant->pool_id)
            ->update(['expired' => bcadd($balance->expired, $free, 0)]);
    }

    /**
     * @param  array<string, mixed>  $input
     * @param  callable(PostgresConnection): CommandEffect  $write
     */
    private function command(AdminProof $proof, string $action, array $input, callable $write): CommandReceipt
    {
        $digest = AdminProof::digest($proof->actor, $proof->source, $proof->spaceId, $action, $proof->resource, $proof->operationKey, 0, $input);
        if ($proof->action !== $action || ! hash_equals($digest, $proof->inputDigest)) {
            throw new CatalogRejection('invalid_admin_proof');
        }
        $identity = new CommandIdentity(new Ref('tariffler', 'space', $proof->spaceId), $proof->source, $action, $proof->operationKey, $digest);
        $checkExpiry = static function (PostgresConnection $db) use ($proof): void {
            if ($proof->validUntil <= CommandJournal::now($db)) {
                throw new CatalogRejection('invalid_admin_proof');
            }
        };
        $checkExpiry($this->store->connection());

        return $this->journal->run($identity, function (PostgresConnection $db) use ($proof, $checkExpiry, $write): CommandEffect {
            $this->store->policyEpoch($db, $proof->spaceId, lock: true);
            $checkExpiry($db);

            return $write($db);
        });
    }

    private static function reject(string $reason): CommandEffect
    {
        return new CommandEffect(CommandResultCode::Rejected, body: ['reason' => $reason]);
    }

    private static function uuid(string $value): string
    {
        if (! Ref::isUuid($value)) {
            throw new InvalidArgumentException('A quota record ID must be a UUID.');
        }

        return strtolower($value);
    }

    /** @return Issue */
    public static function issueInput(
        string $occurrence, Ref $beneficiary, string $agreementRevision, string $quantity,
        DateTimeImmutable $startsAt, ?DateTimeImmutable $expiresAt, Ref $evidence, ?Ref $schedule = null, int $priority = 0,
        ?string $replacedGrantId = null, ?string $amendmentRef = null,
    ): array {
        if ($occurrence === '' || $agreementRevision === '' || $amendmentRef === ''
            || (($replacedGrantId === null) !== ($amendmentRef === null))) {
            throw new InvalidArgumentException('A grant needs an occurrence and a complete amendment pair when replacing a grant.');
        }
        if ($expiresAt !== null && $startsAt >= $expiresAt) {
            throw new InvalidArgumentException('A grant requires a nonempty term.');
        }

        return [
            'occurrence' => Ref::normalizeId($occurrence), 'beneficiary_ref' => $beneficiary->key(), 'agreement_revision' => $agreementRevision,
            'initial_minor' => MinorUnits::validate($quantity), 'starts_at' => CatalogStore::timestamp($startsAt),
            'expires_at' => $expiresAt === null ? null : CatalogStore::timestamp($expiresAt), 'funding_evidence' => $evidence->key(),
            'schedule_ref' => $schedule?->key(), 'priority' => $priority,
            'replaced_grant_id' => $replacedGrantId === null ? null : self::uuid($replacedGrantId), 'amendment_ref' => Ref::normalizeId($amendmentRef),
        ];
    }

    /** @return array{pool_id: string, effective_at: string, reason: string, evidence_ref: string} */
    public static function voidInput(string $poolId, DateTimeImmutable $effectiveAt, string $reason, Ref $evidence): array
    {
        if ($reason === '') {
            throw new InvalidArgumentException('A grant revocation requires a reason.');
        }

        return ['pool_id' => self::uuid($poolId), 'effective_at' => CatalogStore::timestamp($effectiveAt), 'reason' => $reason, 'evidence_ref' => $evidence->key()];
    }

    /** @return array{pool_id: string, as_of: string} */
    public static function expiryInput(string $poolId, DateTimeImmutable $asOf): array
    {
        return ['pool_id' => self::uuid($poolId), 'as_of' => CatalogStore::timestamp($asOf)];
    }

    /**
     * @param  list<string>|null  $sourceGrantIds
     * @return array{recipient_pool_id: string, beneficiary_ref: string, quantity: numeric-string, effective_at: string, source_grant_ids: list<string>}
     */
    public static function transferInput(
        string $recipientPoolId, Ref $beneficiary, string $quantity, DateTimeImmutable $effectiveAt, ?array $sourceGrantIds = null,
    ): array {
        $quantity = MinorUnits::validate($quantity);
        if ($quantity === '0' || $sourceGrantIds === []) {
            throw new InvalidArgumentException('A transfer needs a positive quantity and any explicit source selection must be nonempty.');
        }
        $ids = array_values(array_unique(array_map(self::uuid(...), $sourceGrantIds ?? [])));
        sort($ids, SORT_STRING);

        return [
            'recipient_pool_id' => self::uuid($recipientPoolId), 'beneficiary_ref' => $beneficiary->key(), 'quantity' => $quantity,
            'effective_at' => CatalogStore::timestamp($effectiveAt), 'source_grant_ids' => $ids,
        ];
    }
}
