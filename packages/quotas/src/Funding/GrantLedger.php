<?php

declare(strict_types=1);

namespace Tariffler\Quotas\Funding;

use DateMalformedStringException;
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
use Tariffler\Quotas\Storage\LockOrder;
use Tariffler\Quotas\Storage\QuotaStore;

/**
 * @phpstan-import-type Balance from QuotaStore
 * @phpstan-import-type Grant from QuotaStore
 * @phpstan-import-type Binding from QuotaStore
 * @phpstan-import-type Window from QuotaStore
 *
 * @phpstan-type Issue array{occurrence: string, beneficiary_ref: string, agreement_revision: string, initial_minor: numeric-string, starts_at: string, expires_at: ?string, funding_evidence: string, schedule_ref: ?string, priority: int, replaced_grant_id: ?string, amendment_ref: ?string}
 * @phpstan-type GrantFreeze stdClass&object{id: string, pool_id: string, grant_id: string, effective_grant_id: string, operation_key: string, amount_minor: numeric-string, state: string, reissued_grant_id: ?string, source_ref: string}
 */
final readonly class GrantLedger
{
    public const string ISSUE_GRANT = 'issue_grant';

    public const string VOID_GRANT = 'void_grant';

    public const string EXPIRE_GRANT = 'expire_grant';

    public const string TRANSFER_GRANT = 'transfer_grant';

    public const string PREPARE_REFUND_FREEZE = 'prepare_refund_freeze';

    public const string COMMIT_REFUND_VOID_REISSUE = 'commit_refund_void_reissue';

    public const string RELEASE_REFUND_FREEZE = 'release_refund_freeze';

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
        $occurrenceKey = CanonicalJson::commandDigest([
            'pool_id' => $pool, 'beneficiary_ref' => $input['beneficiary_ref'], 'occurrence' => $input['occurrence'],
            'replaced_grant_id' => $input['replaced_grant_id'], 'amendment_ref' => $input['amendment_ref'],
        ]);
        $existingGrants = [];
        if ($input['replaced_grant_id'] !== null) {
            $original = $this->store->lockGrant($db, $space, $pool, $input['replaced_grant_id']);
            if ($original !== null) {
                $existingGrants[] = ['id' => $original->id, 'pool_id' => $original->pool_id];
                /** @var string|null $replacement */
                $replacement = (clone $grants)->where('replaced_grant_id', $input['replaced_grant_id'])
                    ->where('amendment_ref', $input['amendment_ref'])->value('id');
                if ($replacement !== null) {
                    $existingGrants[] = [
                        'id' => $replacement, 'pool_id' => $pool,
                        'replaced_grant_id' => $input['replaced_grant_id'], 'amendment_ref' => $input['amendment_ref'],
                    ];
                }
            }
        }
        /** @var string|null $existing */
        $existing = $grants->where('occurrence_key', $occurrenceKey)->value('id');
        if ($existing !== null) {
            $existingGrants[] = ['id' => $existing, 'pool_id' => $pool, 'occurrence_key' => $occurrenceKey];
        }

        $quantity = $input['initial_minor'];
        $poolGranted = $balance->granted ?? throw new LogicException('A finite balance needs a granted quantity.');
        $replacementPlan = GrantTransferPlanner::planReplacement(
            $pool, $poolGranted, $input['beneficiary_ref'], $input['occurrence'], $quantity,
            $input['replaced_grant_id'], $input['amendment_ref'], $existingGrants,
        );
        if (! $replacementPlan['ok']) {
            return self::reject($replacementPlan['reason'] ?? 'quantity_overflow');
        }
        if ($replacementPlan['replayed'] && $replacementPlan['grant_id'] !== null) {
            return new CommandEffect(ref: $replacementPlan['grant_id']);
        }
        $total = $replacementPlan['pool_granted_after'] ?? throw new LogicException('Missing updated pool balance.');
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

    public function prepareRefundFreeze(AdminProof $proof, string $poolId, string $amountMinor, string $reason, Ref $evidence): CommandReceipt
    {
        $input = self::refundFreezeInput($poolId, $amountMinor, $reason, $evidence);
        $grantId = self::uuid($proof->resource);
        $space = $proof->spaceId;
        $pool = $input['pool_id'];

        return $this->command($proof, self::PREPARE_REFUND_FREEZE, $input, function (PostgresConnection $db) use (
            $proof, $space, $pool, $grantId, $input,
        ): CommandEffect {
            // The command holds the space fence before balances, grants and refund freezes.
            $balance = $this->store->lockPools($db, $space, [$pool])[$pool] ?? null;
            $grant = $balance === null ? null : $this->store->lockGrant($db, $space, $pool, $grantId);
            if ($balance === null || $grant === null || $balance->mode !== PoolMode::FiniteGrants->value) {
                return self::reject('grant_unavailable');
            }
            $existing = $this->lockGrantFreezes($db, $space, $grantId);
            $sourceKey = $proof->source->key();
            foreach ($existing as $row) {
                if ($row->operation_key === $proof->operationKey && Ref::fromKey($row->source_ref)?->key() === $sourceKey) {
                    if ($row->amount_minor !== $input['amount_minor']) {
                        return self::reject('idempotency_conflict');
                    }

                    return new CommandEffect(ref: $row->id, body: [
                        'grant_id' => $grantId, 'pool_id' => $pool, 'amount_minor' => $row->amount_minor, 'state' => $row->state,
                    ]);
                }
            }
            $now = CommandJournal::now($db);
            if ($grant->voided_at !== null || $now < new DateTimeImmutable($grant->starts_at)
                || ($grant->expires_at !== null && $now >= new DateTimeImmutable($grant->expires_at))) {
                return self::reject('grant_inactive');
            }
            $amount = $input['amount_minor'];
            if (bccomp(QuotaStore::free($grant), $amount, 0) < 0) {
                return self::reject('insufficient_grant_balance');
            }
            $freezeId = (string) Str::uuid();
            $at = CatalogStore::timestamp($now);
            $db->table('trf_grant_freezes')->insert([
                'space_id' => $space, 'id' => $freezeId, 'pool_id' => $pool, 'grant_id' => $grantId,
                'effective_grant_id' => $grantId, 'operation_key' => $proof->operationKey, 'amount_minor' => $amount,
                'state' => 'frozen', 'reason' => $input['reason'], 'evidence_ref' => $input['evidence_ref'],
                'source_ref' => $sourceKey, 'created_at' => $at,
            ]);
            $this->store->query($db, 'trf_grants', $space)->where('id', $grantId)
                ->update(['frozen' => bcadd($grant->frozen, $amount, 0)]);
            $this->store->query($db, 'trf_pool_balances', $space)->where('pool_id', $pool)
                ->update(['frozen' => bcadd($balance->frozen, $amount, 0)]);
            $this->store->movement($db, [
                'space_id' => $space, 'pool_id' => $pool, 'grant_id' => $grantId,
                'effect_key' => 'refund_freeze_prepare:'.$freezeId, 'kind' => 'refund_freeze_prepare',
                'source_ref' => $proof->source->key(), 'delta_frozen' => $amount, 'effective_at' => $at,
            ]);

            return new CommandEffect(ref: $freezeId, body: [
                'grant_id' => $grantId, 'pool_id' => $pool, 'amount_minor' => $amount, 'state' => 'frozen',
            ]);
        });
    }

    public function commitRefundVoidReissue(
        AdminProof $proof, string $poolId, string $freezeId, ?string $reissueAmountMinor,
        DateTimeImmutable $effectiveAt, string $reason, Ref $evidence,
    ): CommandReceipt {
        $input = self::commitRefundInput($poolId, $freezeId, $reissueAmountMinor, $effectiveAt, $reason, $evidence);
        $grantId = self::uuid($proof->resource);
        $space = $proof->spaceId;
        $pool = $input['pool_id'];
        $targetFreezeId = $input['freeze_id'];

        return $this->command($proof, self::COMMIT_REFUND_VOID_REISSUE, $input, function (PostgresConnection $db) use (
            $proof, $space, $pool, $grantId, $targetFreezeId, $effectiveAt, $input,
        ): CommandEffect {
            // The command holds the space fence before balances, grants and refund freezes.
            $balance = $this->store->lockPools($db, $space, [$pool])[$pool] ?? null;
            /** @var object{pool_id: string, grant_id: string, effective_grant_id: string}|null $header */
            $header = $balance === null
                ? null
                : $this->store->query($db, 'trf_grant_freezes', $space)->where('id', $targetFreezeId)->first(['pool_id', 'grant_id', 'effective_grant_id']);
            if ($balance === null || $header === null || $header->pool_id !== $pool || $header->grant_id !== $grantId) {
                return self::reject('freeze_unavailable');
            }
            $effectiveGrantId = $header->effective_grant_id;
            $lockedGrants = $this->lockPoolGrants($db, $space, $pool, [$grantId, $effectiveGrantId]);
            $grant = $lockedGrants[$effectiveGrantId] ?? null;
            $freezes = $grant === null ? [] : $this->lockGrantFreezes($db, $space, $effectiveGrantId);
            $freeze = $freezes[$targetFreezeId] ?? null;
            if ($grant === null || $freeze === null) {
                return self::reject('freeze_unavailable');
            }
            if ($freeze->state === 'committed') {
                return new CommandEffect(ref: $freeze->id, body: [
                    'grant_id' => $grantId, 'pool_id' => $pool, 'state' => 'committed',
                    'reissued_grant_id' => $freeze->reissued_grant_id,
                ]);
            }
            if ($freeze->state !== 'frozen') {
                return self::reject('freeze_already_resolved');
            }
            if ($effectiveAt < new DateTimeImmutable($grant->starts_at)
                || ($grant->expires_at !== null && $effectiveAt >= new DateTimeImmutable($grant->expires_at))) {
                return self::reject('grant_inactive_at_void');
            }

            $remainingFree = QuotaStore::free($grant);
            $reissue = $input['reissue_amount_minor'] ?? $remainingFree;
            if (bccomp($reissue, $remainingFree, 0) > 0) {
                return self::reject('reissue_exceeds_unused_balance');
            }

            $siblingIds = [];
            $siblingFrozen = '0';
            foreach ($freezes as $row) {
                if ($row->id !== $targetFreezeId && $row->state === 'frozen') {
                    $siblingIds[] = $row->id;
                    $siblingFrozen = bcadd($siblingFrozen, $row->amount_minor, 0);
                }
            }

            $frozenAmount = $freeze->amount_minor;
            $totalUnfrozenOnGrant = bcadd($frozenAmount, $siblingFrozen, 0);
            $voidTotalOnGrant = bcadd($remainingFree, $totalUnfrozenOnGrant, 0);
            $replacementGranted = bcadd($reissue, $siblingFrozen, 0);
            $basePoolGranted = $balance->granted ?? throw new LogicException('A finite balance needs a granted quantity.');
            $newPoolGranted = bccomp($replacementGranted, '0', 0) > 0 ? bcadd($basePoolGranted, $replacementGranted, 0) : $basePoolGranted;
            $newGrantExpired = bcadd($grant->expired, $voidTotalOnGrant, 0);
            $newPoolExpired = bcadd($balance->expired, $voidTotalOnGrant, 0);
            if (strlen($newPoolGranted) > 38 || strlen($newGrantExpired) > 38 || strlen($newPoolExpired) > 38) {
                return self::reject('quantity_overflow');
            }

            $now = CommandJournal::now($db);
            $nowTimestamp = CatalogStore::timestamp($now);
            $source = $proof->source->key();
            $newGrantFrozen = bcsub($grant->frozen, $totalUnfrozenOnGrant, 0);
            $newPoolFrozen = bcsub($balance->frozen, $frozenAmount, 0);

            $grantUpdate = ['frozen' => $newGrantFrozen, 'expired' => $newGrantExpired];
            if ($grant->voided_at === null) {
                $grantUpdate += [
                    'voided_at' => $input['effective_at'],
                    'void_reason' => $input['reason'],
                    'void_evidence_ref' => $input['evidence_ref'],
                    'void_source_ref' => $source,
                ];
            }
            $this->store->query($db, 'trf_grants', $space)->where('id', $effectiveGrantId)->update($grantUpdate);

            $this->store->movement($db, [
                'space_id' => $space, 'pool_id' => $pool, 'grant_id' => $effectiveGrantId,
                'effect_key' => 'refund_freeze_commit:'.$targetFreezeId, 'kind' => 'refund_freeze_commit',
                'source_ref' => $source, 'delta_frozen' => bcsub('0', $totalUnfrozenOnGrant, 0),
                'delta_expired' => $voidTotalOnGrant, 'effective_at' => $input['effective_at'],
            ]);

            $reissuedGrantId = null;
            if (bccomp($replacementGranted, '0', 0) > 0) {
                $reissuedGrantId = (string) Str::uuid();
                $amendmentRef = 'refund:'.$targetFreezeId;
                $occurrenceKey = CanonicalJson::commandDigest([
                    'pool_id' => $pool, 'beneficiary_ref' => $grant->beneficiary_ref, 'occurrence' => $amendmentRef,
                    'replaced_grant_id' => $effectiveGrantId, 'amendment_ref' => $amendmentRef,
                ]);
                $db->table('trf_grants')->insert([
                    'id' => $reissuedGrantId, 'space_id' => $space, 'pool_id' => $pool, 'occurrence_key' => $occurrenceKey,
                    'schedule_ref' => $grant->schedule_ref, 'replaced_grant_id' => $effectiveGrantId, 'amendment_ref' => $amendmentRef,
                    'beneficiary_ref' => $grant->beneficiary_ref, 'agreement_revision' => $grant->agreement_revision,
                    'initial_minor' => $replacementGranted, 'granted' => $replacementGranted, 'frozen' => $siblingFrozen,
                    'priority' => $grant->priority, 'starts_at' => $input['effective_at'], 'expires_at' => $grant->expires_at,
                    'created_at' => $nowTimestamp, 'funding_evidence' => $input['evidence_ref'],
                ]);
                $this->store->movement($db, [
                    'space_id' => $space, 'pool_id' => $pool, 'grant_id' => $reissuedGrantId,
                    'effect_key' => 'grant_issue:'.$reissuedGrantId, 'kind' => 'grant_issue',
                    'source_ref' => $source, 'delta_granted' => $replacementGranted, 'effective_at' => $input['effective_at'],
                ]);
                if ($siblingIds !== []) {
                    $this->store->movement($db, [
                        'space_id' => $space, 'pool_id' => $pool, 'grant_id' => $reissuedGrantId,
                        'effect_key' => 'refund_freeze_migrate:'.$targetFreezeId, 'kind' => 'refund_freeze_migrate',
                        'source_ref' => $source, 'delta_frozen' => $siblingFrozen, 'effective_at' => $input['effective_at'],
                    ]);
                    $this->store->query($db, 'trf_grant_freezes', $space)->whereIn('id', $siblingIds)
                        ->update(['effective_grant_id' => $reissuedGrantId]);
                }
            }

            $this->store->query($db, 'trf_pool_balances', $space)->where('pool_id', $pool)->update([
                'granted' => $newPoolGranted,
                'frozen' => $newPoolFrozen,
                'expired' => $newPoolExpired,
            ]);
            $this->store->query($db, 'trf_grant_freezes', $space)->where('id', $targetFreezeId)->update([
                'state' => 'committed',
                'reissued_grant_id' => $reissuedGrantId,
                'resolved_at' => $nowTimestamp,
            ]);

            return new CommandEffect(ref: $targetFreezeId, body: [
                'grant_id' => $grantId, 'pool_id' => $pool, 'state' => 'committed',
                'refunded_minor' => $frozenAmount, 'voided_minor' => bcadd($remainingFree, $frozenAmount, 0),
                'reissued_minor' => $reissue, 'reissued_grant_id' => $reissuedGrantId,
            ]);
        });
    }

    public function releaseRefundFreeze(AdminProof $proof, string $poolId, string $freezeId, string $reason, Ref $evidence): CommandReceipt
    {
        $input = self::releaseFreezeInput($poolId, $freezeId, $reason, $evidence);
        $grantId = self::uuid($proof->resource);
        $space = $proof->spaceId;
        $pool = $input['pool_id'];
        $targetFreezeId = $input['freeze_id'];

        return $this->command($proof, self::RELEASE_REFUND_FREEZE, $input, function (PostgresConnection $db) use (
            $proof, $space, $pool, $grantId, $targetFreezeId,
        ): CommandEffect {
            // The command holds the space fence before balances, grants and refund freezes.
            $balance = $this->store->lockPools($db, $space, [$pool])[$pool] ?? null;
            /** @var object{pool_id: string, grant_id: string, effective_grant_id: string}|null $header */
            $header = $balance === null
                ? null
                : $this->store->query($db, 'trf_grant_freezes', $space)->where('id', $targetFreezeId)->first(['pool_id', 'grant_id', 'effective_grant_id']);
            if ($balance === null || $header === null || $header->pool_id !== $pool || $header->grant_id !== $grantId) {
                return self::reject('freeze_unavailable');
            }
            $effectiveGrantId = $header->effective_grant_id;
            $lockedGrants = $this->lockPoolGrants($db, $space, $pool, [$grantId, $effectiveGrantId]);
            $grant = $lockedGrants[$effectiveGrantId] ?? null;
            $freezes = $grant === null ? [] : $this->lockGrantFreezes($db, $space, $effectiveGrantId);
            $freeze = $freezes[$targetFreezeId] ?? null;
            if ($grant === null || $freeze === null) {
                return self::reject('freeze_unavailable');
            }
            if ($freeze->state === 'released') {
                return new CommandEffect(ref: $freeze->id, body: [
                    'grant_id' => $grantId, 'pool_id' => $pool, 'amount_minor' => $freeze->amount_minor,
                    'state' => 'released', 'free_minor' => QuotaStore::free($grant),
                ]);
            }
            if ($freeze->state !== 'frozen') {
                return self::reject('freeze_already_resolved');
            }

            $amount = $freeze->amount_minor;
            $now = CommandJournal::now($db);
            $nowTimestamp = CatalogStore::timestamp($now);
            $cutoff = $grant->voided_at ?? $grant->expires_at;
            $closed = ($cutoff !== null && new DateTimeImmutable($cutoff) <= $now)
                || $this->store->query($db, 'trf_movements', $space)
                    ->whereIn('effect_key', ['grant_expire:'.$effectiveGrantId, 'grant_void:'.$effectiveGrantId])->exists();
            $expired = $closed ? $amount : '0';
            $newGrantFrozen = bcsub($grant->frozen, $amount, 0);
            $newGrantExpired = bcadd($grant->expired, $expired, 0);
            $this->store->query($db, 'trf_grants', $space)->where('id', $effectiveGrantId)
                ->update(['frozen' => $newGrantFrozen, 'expired' => $newGrantExpired]);
            $this->store->query($db, 'trf_pool_balances', $space)->where('pool_id', $pool)
                ->update(['frozen' => bcsub($balance->frozen, $amount, 0), 'expired' => bcadd($balance->expired, $expired, 0)]);
            $this->store->movement($db, [
                'space_id' => $space, 'pool_id' => $pool, 'grant_id' => $effectiveGrantId,
                'effect_key' => 'refund_freeze_release:'.$targetFreezeId, 'kind' => 'refund_freeze_release',
                'source_ref' => $proof->source->key(), 'delta_frozen' => bcsub('0', $amount, 0),
                'delta_expired' => $expired, 'effective_at' => $nowTimestamp,
            ]);
            $this->store->query($db, 'trf_grant_freezes', $space)->where('id', $targetFreezeId)->update([
                'state' => 'released',
                'resolved_at' => $nowTimestamp,
            ]);

            $grant->frozen = $newGrantFrozen;
            $grant->expired = $newGrantExpired;

            return new CommandEffect(ref: $targetFreezeId, body: [
                'grant_id' => $grantId, 'pool_id' => $pool, 'amount_minor' => $amount,
                'state' => 'released', 'free_minor' => QuotaStore::free($grant),
            ]);
        });
    }

    /**
     * @param  list<string>  $grantIds
     * @return array<string, Grant>
     */
    private function lockPoolGrants(PostgresConnection $db, string $space, string $poolId, array $grantIds): array
    {
        $sorted = LockOrder::sortIds($grantIds);
        if ($sorted === []) {
            return [];
        }

        /** @var list<Grant> $rows */
        $rows = $this->store->query($db, 'trf_grants', $space)
            ->where('pool_id', $poolId)
            ->whereIn('id', $sorted)
            ->orderBy('id')
            ->lock('for no key update')
            ->get()
            ->all();

        $keyed = [];
        foreach ($rows as $row) {
            $keyed[$row->id] = $row;
        }

        return $keyed;
    }

    /** @return array<string, GrantFreeze> */
    private function lockGrantFreezes(PostgresConnection $db, string $space, string $effectiveGrantId): array
    {
        /** @var list<GrantFreeze> $rows */
        $rows = $this->store->query($db, 'trf_grant_freezes', $space)
            ->where('effective_grant_id', $effectiveGrantId)
            ->orderBy('id')
            ->lock('for no key update')
            ->get()
            ->all();

        $keyed = [];
        foreach ($rows as $row) {
            $keyed[$row->id] = $row;
        }

        return $keyed;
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
        $donorGranted = $from->granted ?? throw new LogicException('Missing donor grant balance.');
        $recipientGranted = $to->granted ?? throw new LogicException('Missing recipient grant balance.');
        $available = $this->store->activeGrants($db, $space, $donor, $at, lock: true, onlyIds: $sourceGrantIds);
        $grantInputs = [];
        foreach ($available as $index => $grant) {
            $grantInputs[] = [
                'id' => $grant->id,
                'pool_id' => $grant->pool_id,
                'granted' => $grant->granted,
                'held' => $grant->held,
                'used' => $grant->used,
                'expired' => $grant->expired,
                'frozen' => $grant->frozen ?? '0',
                'priority' => $grant->priority,
                'starts_at' => $grant->starts_at,
                'expires_at' => $grant->expires_at,
                'voided_at' => $grant->voided_at,
                // Preserve exact DB ordering tie-break when created_at is absent on legacy rows.
                'created_at' => property_exists($grant, 'created_at') && is_string($grant->created_at)
                    ? $grant->created_at
                    : sprintf('1970-01-01T%02d:%02d:%02dZ', intdiv($index, 3600) % 24, intdiv($index, 60) % 60, $index % 60),
                'beneficiary_ref' => $grant->beneficiary_ref,
                'agreement_revision' => $grant->agreement_revision,
                'schedule_ref' => $grant->schedule_ref,
                'funding_evidence' => $grant->funding_evidence,
            ];
        }
        $operation = CanonicalJson::commandDigest(['source' => $proof->source, 'kind' => self::TRANSFER_GRANT, 'operation' => $proof->operationKey]);
        $plan = GrantTransferPlanner::planTransfer(
            donorPoolId: $donor,
            recipientPoolId: $recipient,
            donorPoolMeterId: $from->meter_id,
            recipientPoolMeterId: $to->meter_id,
            donorPoolMode: $from->mode,
            recipientPoolMode: $to->mode,
            donorPoolGranted: $donorGranted,
            recipientPoolGranted: $recipientGranted,
            grants: $grantInputs,
            quantity: $quantity,
            at: $at,
            beneficiary: $beneficiary,
            transferOperation: $operation,
            sourceGrantIds: $sourceGrantIds,
            spaceId: $space,
            sourceRef: $proof->source->key(),
            recordedAt: CommandJournal::now($db),
            idGenerator: static fn (string $pair): string => (string) Str::uuid(),
        );
        if (! $plan['ok']) {
            return self::reject($plan['reason'] ?? 'insufficient_grants');
        }
        foreach ($plan['donor_updates'] as $update) {
            $this->store->query($db, 'trf_grants', $space)->where('id', $update['grant_id'])
                ->update(['granted' => $update['granted_after']]);
        }
        $this->store->insert($db, 'trf_grants', $plan['recipient_grants']);
        $this->store->insert($db, 'trf_movements', $plan['movements']);
        $balances = $this->store->query($db, 'trf_pool_balances', $space);
        (clone $balances)->where('pool_id', $donor)->update(['granted' => $plan['donor_pool_granted_after']]);
        $balances->where('pool_id', $recipient)->update(['granted' => $plan['recipient_pool_granted_after']]);
        $result = array_map(
            static fn (array $part): array => [
                'source_grant_id' => $part['source_grant_id'],
                'grant_id' => $part['grant_id'],
                'quantity' => $part['quantity'],
                'transfer_ref' => $part['transfer_ref'],
            ],
            $plan['parts'],
        );

        return new CommandEffect(ref: $operation, body: ['parts' => $result]);
    }

    /**
     * A null eligible or available value is unlimited. The mode also distinguishes seat capacity from grants.
     *
     * @return array{mode: PoolMode, eligible: ?string, available: ?string, monthly_limit: ?string, monthly_remaining: ?string, binding_window_id: ?string}
     */
    /** @return array{mode: PoolMode, eligible: ?string, available: ?string, monthly_limit: ?string, monthly_remaining: ?string, binding_window_id: ?string} */
    public function remaining(string $space, string $poolId, DateTimeImmutable $at, ?string $bindingId = null): array
    {
        $pool = self::uuid($poolId);

        return $this->store->snapshot(function (PostgresConnection $db) use ($space, $pool, $at, $bindingId): array {
            $balance = $this->store->balance($db, $space, $pool) ?? throw new CatalogRejection('pool_unavailable');
            $mode = PoolMode::from($balance->mode);
            $eligible = match ($mode) {
                PoolMode::FiniteGrants => $this->eligibleOn($db, $space, $pool, $at),
                PoolMode::Unlimited => null,
                PoolMode::Seats, PoolMode::Capacity => bcsub($balance->granted ?? throw new LogicException('Missing pool capacity.'), bcadd($balance->held, $balance->used, 0), 0),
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

    /**
     * Pure finite-grant remaining calculation at explicit boundary $at over half-open term [$startsAt, $expiresAt).
     *
     * Missing, negative, non-canonical, over-consumed, invalid-term, not-started, voided, or expired grants never
     * become unlimited (null): `available` is always a canonical non-negative numeric(38,0) string, returning '0'
     * when the grant cannot supply units. Permanent grants (`expires_at === null`) remain quantity-bounded unless
     * `$requireExpiry` is true.
     *
     * @return array{
     *     status: 'active'|'not_started'|'expired'|'voided'|'invalid_term'|'invalid_quantity'|'over_consumed'|'missing_basis',
     *     valid: bool,
     *     active: bool,
     *     unlimited: false,
     *     available: numeric-string,
     *     granted: ?numeric-string,
     *     used: ?numeric-string,
     *     held: ?numeric-string,
     *     expired: ?numeric-string,
     *     frozen: ?numeric-string,
     *     starts_at: ?string,
     *     expires_at: ?string,
     *     voided_at: ?string,
     *     at: string,
     *     reason: ?string
     * }
     */
    public static function remainingPure(
        ?string $granted,
        ?string $used,
        DateTimeImmutable $at,
        ?DateTimeImmutable $startsAt,
        ?DateTimeImmutable $expiresAt,
        ?string $held = '0',
        ?string $expired = '0',
        ?string $frozen = '0',
        ?DateTimeImmutable $voidedAt = null,
        bool $requireExpiry = false,
    ): array {
        $atStamp = CatalogStore::timestamp($at);
        $startsStamp = $startsAt === null ? null : CatalogStore::timestamp($startsAt);
        $expiresStamp = $expiresAt === null ? null : CatalogStore::timestamp($expiresAt);
        $voidedStamp = $voidedAt === null ? null : CatalogStore::timestamp($voidedAt);

        $rawQuantities = [
            'granted' => $granted,
            'used' => $used,
            'held' => $held,
            'expired' => $expired,
            'frozen' => $frozen,
        ];
        /** @var array<string, ?numeric-string> $parsed */
        $parsed = [];
        $missingQuantity = false;
        $invalidQuantity = false;
        foreach ($rawQuantities as $field => $raw) {
            if ($raw === null) {
                $parsed[$field] = null;
                $missingQuantity = true;

                continue;
            }
            $valid = self::parseQuantity($raw);
            $parsed[$field] = $valid;
            if ($valid === null) {
                $invalidQuantity = true;
            }
        }

        $base = [
            'unlimited' => false,
            'granted' => $parsed['granted'],
            'used' => $parsed['used'],
            'held' => $parsed['held'],
            'expired' => $parsed['expired'],
            'frozen' => $parsed['frozen'],
            'starts_at' => $startsStamp,
            'expires_at' => $expiresStamp,
            'voided_at' => $voidedStamp,
            'at' => $atStamp,
        ];

        if ($invalidQuantity) {
            return ['status' => 'invalid_quantity', 'valid' => false, 'active' => false, 'available' => '0', 'reason' => 'grant_quantity_invalid'] + $base;
        }
        if ($missingQuantity || $parsed['granted'] === null || $parsed['used'] === null
            || $parsed['held'] === null || $parsed['expired'] === null || $parsed['frozen'] === null) {
            return ['status' => 'missing_basis', 'valid' => false, 'active' => false, 'available' => '0', 'reason' => 'grant_quantity_missing'] + $base;
        }
        if ($startsAt === null) {
            return ['status' => 'missing_basis', 'valid' => false, 'active' => false, 'available' => '0', 'reason' => 'grant_start_missing'] + $base;
        }
        if ($requireExpiry && $expiresAt === null) {
            return ['status' => 'missing_basis', 'valid' => false, 'active' => false, 'available' => '0', 'reason' => 'grant_expiry_missing'] + $base;
        }
        if ($expiresAt !== null && $startsAt >= $expiresAt) {
            return ['status' => 'invalid_term', 'valid' => false, 'active' => false, 'available' => '0', 'reason' => 'grant_term_invalid'] + $base;
        }

        $committed = bcadd(bcadd(bcadd($parsed['held'], $parsed['used'], 0), $parsed['expired'], 0), $parsed['frozen'], 0);
        if (bccomp($committed, $parsed['granted'], 0) > 0) {
            return ['status' => 'over_consumed', 'valid' => false, 'active' => false, 'available' => '0', 'reason' => 'grant_over_consumed'] + $base;
        }
        if ($at < $startsAt) {
            return ['status' => 'not_started', 'valid' => true, 'active' => false, 'available' => '0', 'reason' => 'grant_not_started'] + $base;
        }
        if ($voidedAt !== null && $at >= $voidedAt) {
            return ['status' => 'voided', 'valid' => true, 'active' => false, 'available' => '0', 'reason' => 'grant_voided'] + $base;
        }
        if ($expiresAt !== null && $at >= $expiresAt) {
            return ['status' => 'expired', 'valid' => true, 'active' => false, 'available' => '0', 'reason' => 'grant_expired'] + $base;
        }

        return [
            'status' => 'active',
            'valid' => true,
            'active' => true,
            'available' => bcsub($parsed['granted'], $committed, 0),
            'reason' => null,
        ] + $base;
    }

    /**
     * Pure pool aggregation over finite grant rows at explicit boundary $at.
     * Expired, voided, not-started, missing, negative, or over-consumed grants contribute '0' and never expand
     * available quantity. When $grants is null (missing source), fails closed with available='0' and
     * status='source_unavailable'.
     *
     * @param  list<array{
     *     id?: string,
     *     granted: ?string,
     *     used: ?string,
     *     held?: ?string,
     *     expired?: ?string,
     *     frozen?: ?string,
     *     starts_at: DateTimeImmutable|string|null,
     *     expires_at: DateTimeImmutable|string|null,
     *     voided_at?: DateTimeImmutable|string|null
     * }>|null  $grants
     * @return array{
     *     status: 'known'|'source_unavailable',
     *     unlimited: false,
     *     available: numeric-string,
     *     active_count: int,
     *     inactive_count: int,
     *     invalid_count: int,
     *     reason: ?string,
     *     results: list<array{id: ?string, status: string, valid: bool, active: bool, available: numeric-string, reason: ?string}>
     * }
     */
    public static function poolRemainingPure(
        ?array $grants,
        DateTimeImmutable $at,
        bool $requireExpiry = false,
    ): array {
        if ($grants === null) {
            return [
                'status' => 'source_unavailable',
                'unlimited' => false,
                'available' => '0',
                'active_count' => 0,
                'inactive_count' => 0,
                'invalid_count' => 0,
                'reason' => 'grant_source_unavailable',
                'results' => [],
            ];
        }

        $available = '0';
        $activeCount = 0;
        $inactiveCount = 0;
        $invalidCount = 0;
        $results = [];

        foreach ($grants as $grant) {
            $id = $grant['id'] ?? null;
            $startsAt = self::parseInstant($grant['starts_at']);
            $expiresAt = self::parseInstant($grant['expires_at']);
            $voidedAt = self::parseInstant($grant['voided_at'] ?? null);

            $invalidInstant = ($grant['starts_at'] !== null && $startsAt === false)
                || ($grant['expires_at'] !== null && $expiresAt === false)
                || (($grant['voided_at'] ?? null) !== null && $voidedAt === false);
            if ($invalidInstant) {
                $invalidCount++;
                $results[] = [
                    'id' => $id,
                    'status' => 'invalid_term',
                    'valid' => false,
                    'active' => false,
                    'available' => '0',
                    'reason' => 'grant_term_invalid',
                ];

                continue;
            }

            $evaluated = self::remainingPure(
                $grant['granted'],
                $grant['used'],
                $at,
                $startsAt === false ? null : $startsAt,
                $expiresAt === false ? null : $expiresAt,
                array_key_exists('held', $grant) ? $grant['held'] : '0',
                array_key_exists('expired', $grant) ? $grant['expired'] : '0',
                array_key_exists('frozen', $grant) ? $grant['frozen'] : '0',
                $voidedAt === false ? null : $voidedAt,
                $requireExpiry,
            );
            $available = bcadd($available, $evaluated['available'], 0);
            if (! $evaluated['valid']) {
                $invalidCount++;
            } elseif ($evaluated['active']) {
                $activeCount++;
            } else {
                $inactiveCount++;
            }
            $results[] = [
                'id' => $id,
                'status' => $evaluated['status'],
                'valid' => $evaluated['valid'],
                'active' => $evaluated['active'],
                'available' => $evaluated['available'],
                'reason' => $evaluated['reason'],
            ];
        }

        return [
            'status' => 'known',
            'unlimited' => false,
            'available' => $available,
            'active_count' => $activeCount,
            'inactive_count' => $inactiveCount,
            'invalid_count' => $invalidCount,
            'reason' => null,
            'results' => $results,
        ];
    }

    /**
     * @internal
     *
     * @return numeric-string
     */
    public function eligibleOn(PostgresConnection $db, string $space, string $pool, DateTimeImmutable $at): string
    {
        $grants = $this->store->activeGrants($db, $space, $pool, $at);
        $laterGranted = [];
        $laterExpired = [];
        $movements = $this->store->query($db, 'trf_movements', $space)->where('pool_id', $pool)
            ->where('effective_at', '>', CatalogStore::timestamp($at))
            ->whereIn('kind', ['grant_void', 'grant_expire', 'transfer_out', 'refund_freeze_release']);
        /** @var object{grant_id: string, delta_granted: numeric-string, delta_expired: numeric-string} $movement */
        foreach ($movements->cursor() as $movement) {
            $laterGranted[$movement->grant_id] = bcadd($laterGranted[$movement->grant_id] ?? '0', $movement->delta_granted, 0);
            $laterExpired[$movement->grant_id] = bcadd($laterExpired[$movement->grant_id] ?? '0', $movement->delta_expired, 0);
        }
        $eligible = '0';
        foreach ($grants as $grant) {
            $adjustedGranted = bcsub($grant->granted, $laterGranted[$grant->id] ?? '0', 0);
            $adjustedExpired = bcsub($grant->expired, $laterExpired[$grant->id] ?? '0', 0);
            $evaluated = self::remainingPure(
                $adjustedGranted,
                $grant->used,
                $at,
                new DateTimeImmutable($grant->starts_at),
                $grant->expires_at === null ? null : new DateTimeImmutable($grant->expires_at),
                $grant->held,
                $adjustedExpired,
                $grant->frozen ?? '0',
                $grant->voided_at === null ? null : new DateTimeImmutable($grant->voided_at),
            );
            $eligible = bcadd($eligible, $evaluated['available'], 0);
        }

        return $eligible;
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

    /** @return array{pool_id: string, amount_minor: numeric-string, reason: string, evidence_ref: string} */
    public static function refundFreezeInput(string $poolId, string $amountMinor, string $reason, Ref $evidence): array
    {
        $amount = MinorUnits::validate($amountMinor);
        if ($amount === '0' || $reason === '') {
            throw new InvalidArgumentException('A refund freeze requires a positive amount and a reason.');
        }

        return [
            'pool_id' => self::uuid($poolId),
            'amount_minor' => $amount,
            'reason' => $reason,
            'evidence_ref' => $evidence->key(),
        ];
    }

    /** @return array{pool_id: string, freeze_id: string, reissue_amount_minor: ?numeric-string, effective_at: string, reason: string, evidence_ref: string} */
    public static function commitRefundInput(
        string $poolId, string $freezeId, ?string $reissueAmountMinor, DateTimeImmutable $effectiveAt, string $reason, Ref $evidence,
    ): array {
        if ($reason === '') {
            throw new InvalidArgumentException('Committing a refund void requires a reason.');
        }

        return [
            'pool_id' => self::uuid($poolId),
            'freeze_id' => self::uuid($freezeId),
            'reissue_amount_minor' => $reissueAmountMinor === null ? null : MinorUnits::validate($reissueAmountMinor),
            'effective_at' => CatalogStore::timestamp($effectiveAt),
            'reason' => $reason,
            'evidence_ref' => $evidence->key(),
        ];
    }

    /** @return array{pool_id: string, freeze_id: string, reason: string, evidence_ref: string} */
    public static function releaseFreezeInput(string $poolId, string $freezeId, string $reason, Ref $evidence): array
    {
        if ($reason === '') {
            throw new InvalidArgumentException('Releasing a refund freeze requires a reason.');
        }

        return [
            'pool_id' => self::uuid($poolId),
            'freeze_id' => self::uuid($freezeId),
            'reason' => $reason,
            'evidence_ref' => $evidence->key(),
        ];
    }
}
