<?php

declare(strict_types=1);

namespace Tariffler\Quotas\Usage;

use DateTimeImmutable;
use Illuminate\Database\PostgresConnection;
use InvalidArgumentException;
use LogicException;
use Tariffler\Core\Access\AuthorityHeads;
use Tariffler\Core\Access\DecideAccess;
use Tariffler\Core\Catalog\CatalogRejection;
use Tariffler\Core\Contracts\AuthorityVerifier;
use Tariffler\Core\Data\AccessQuery;
use Tariffler\Core\Data\AuthorityProof;
use Tariffler\Core\Data\CanonicalJson;
use Tariffler\Core\Data\CommandIdentity;
use Tariffler\Core\Database\CentralConnection;
use Tariffler\Core\Enums\DecisionOutcome;
use Tariffler\Core\Enums\DecisionReason;
use Tariffler\Core\Storage\CommandJournal;
use Tariffler\Quotas\Data\ReservationReceipt;
use Tariffler\Quotas\Data\UsageFact;
use Tariffler\Quotas\Enums\PoolMode;
use Tariffler\Quotas\Enums\ReservationState;
use Tariffler\Quotas\Funding\ConfigureFunding;
use Tariffler\Quotas\Funding\GrantLedger;
use Tariffler\Quotas\Funding\MinorUnits;
use Tariffler\Quotas\Storage\QuotaStore;
use Tariffler\Quotas\Storage\UsageRevisions;
use Tariffler\Quotas\Storage\UsageStore;

final readonly class ReadUsage
{
    public const string REMAINING = 'remaining';

    public const string EXPLAIN = 'explain_usage';

    public const string EXPLAIN_FUNDING = 'explain_usage_funding';

    public const string EXPLAIN_EVIDENCE = 'explain_usage_evidence';

    public function __construct(
        private CommandJournal $journal,
        private AuthorityVerifier $verifier,
        private DecideAccess $access,
        private ConfigureFunding $funding,
        private GrantLedger $ledger,
        private QuotaStore $quotas,
        private UsageStore $store,
        private UsageRevisions $revisions,
        private AuthorityHeads $authority,
    ) {}

    /** @return array<string, mixed> */
    public function explain(UsageFact $fact, int $revision, AccessQuery $viewer): array
    {
        if ($revision < 1) {
            throw new InvalidArgumentException('A usage explanation requires a positive revision.');
        }
        $query = new AccessQuery(
            $viewer->space, $viewer->viewer ?? $viewer->actor, $viewer->beneficiary, $viewer->featureKey, $viewer->serviceContext,
            seller: $viewer->seller, environment: $viewer->environment, coveragePath: $viewer->coveragePath,
        );
        $space = UsageStore::uuid($query->space->externalId);
        $key = CanonicalJson::commandDigest([$fact->source, $fact->factId, (string) $revision]);
        $proof = $this->verifier->verify($query, self::EXPLAIN, $key);
        $funding = $this->verifier->verify($query, self::EXPLAIN_FUNDING, $key);
        $evidence = $this->verifier->verify($query, self::EXPLAIN_EVIDENCE, $key);

        return $this->quotas->snapshot(function (PostgresConnection $db) use ($fact, $revision, $query, $space, $key, $proof, $funding, $evidence): array {
            $reason = $this->explainProof($db, $query, $key, self::EXPLAIN, $proof);
            if ($reason !== null) {
                return ['reason' => $reason->value];
            }
            $row = $this->revisions->revision($db, $space, $fact->source, $fact->factId, $revision);
            if ($row === null) {
                return ['reason' => 'fact_unavailable'];
            }
            $snapshot = $this->store->snapshotById($db, $space, $row->snapshot_id);
            if (! UsageStore::sameSubject($query, $snapshot)) {
                return ['reason' => 'fact_unavailable'];
            }
            $result = (array) CanonicalJson::decodeStoredObject($row->result_body);
            $resolutionQuery = $this->store->table($db, 'trf_resolutions', $space)->where('usage_revision_id', $row->id);
            $resolution = $resolutionQuery->first(['quantity', 'disposition']);
            $head = $this->revisions->revision($db, $space, $fact->source, $fact->factId);
            $body = [
                'fact_id' => $row->fact_id, 'revision' => $row->revision, 'quantity' => $row->quantity, 'unit' => $row->unit,
                'current' => $row->id === $head?->id,
            ] + array_intersect_key($result, array_flip(['included', 'billable', 'unresolved', 'reason']));
            if ($resolution !== null) {
                $body['resolution'] = (array) $resolution;
            }
            if ($this->explainProof($db, $query, $key, self::EXPLAIN_FUNDING, $funding) === null) {
                $body += array_intersect_key($result, array_flip(['original_basis_ref', 'payer_ref', 'period_ref', 'commercial_mapping']));
            }
            if ($this->explainProof($db, $query, $key, self::EXPLAIN_EVIDENCE, $evidence) === null) {
                $body['digest'] = $row->digest;
                $body['snapshot_id'] = $row->snapshot_id;
                $body['evidence_ref'] = $row->evidence_ref;
                $body['resolution_evidence'] = $resolutionQuery->first(['evidence_ref', 'evidence_digest', 'reason_ref']);
            }

            return $body;
        });
    }

    private function explainProof(PostgresConnection $db, AccessQuery $query, string $key, string $action, AuthorityProof $proof): ?DecisionReason
    {
        return AuthorityHeads::binds($proof, $query, $action, $key)
            ? $this->authority->check($db, $query->space->externalId, $proof->evidences, $action, CommandJournal::now($db))
            : DecisionReason::AuthorityUnavailable;
    }

    /**
     * The host authorizes the current caller for the space, source and command before looking up its receipt.
     * The journal reads only committed data on the direct central connection.
     */
    public function status(CommandIdentity $identity): ?ReservationReceipt
    {
        $command = $this->journal->lookup($identity);
        if ($command === null) {
            return null;
        }
        $row = $command->resultRef === null ? null : $this->store->reservation(
            CentralConnection::database(direct: true), $command->spaceId, $command->resultRef,
        );

        return new ReservationReceipt(
            $command, currentState: $row === null ? null : ReservationState::from($row->state), currentFence: $row?->fence,
            currentStateVersion: $row?->state_version, currentAttempt: $row?->dispatch_attempt,
            currentLeaseUntil: $row === null ? null : new DateTimeImmutable($row->lease_until),
        );
    }

    /** @return array<string, mixed> */
    public function remaining(AccessQuery $query, string $meter, ?DateTimeImmutable $at = null): array
    {
        $meter = UsageStore::uuid($meter);
        if ($at !== null) {
            $query = new AccessQuery(
                $query->space, $query->actor, $query->beneficiary, $query->featureKey, $query->serviceContext,
                $at, $query->knownAt, $query->knownEpoch, $query->viewer, $query->seller, $query->environment,
                coveragePath: $query->coveragePath,
            );
        }
        $proof = $this->verifier->verify($query, self::REMAINING);

        return $this->quotas->snapshot(function (PostgresConnection $db) use ($query, $meter, $proof): array {
            $at = $query->effectiveAt ?? CommandJournal::now($db);
            $decision = $this->access->onSnapshot($db, $query, $proof, self::REMAINING, required: true);
            $result = ['outcome' => $decision->outcome, 'reason' => $decision->reason, 'policy_epoch' => $decision->policyEpoch, 'effective_at' => $at];
            if ($decision->outcome !== DecisionOutcome::Allow) {
                return $result;
            }
            $space = $query->space->externalId;
            ['binding' => $binding, 'reason' => $reason] = $this->funding->bindingAt($db, $space, $decision, $meter, $at, coveragePath: $query->coveragePath);
            if ($binding === null) {
                return array_replace($result, ['outcome' => DecisionOutcome::Unresolved, 'reason' => $reason]);
            }

            $poolIds = $this->funding->bindingPools($db, $space, $binding);
            $primaryPoolId = $poolIds[0] ?? $binding->pool_id;
            $primaryBalance = $this->quotas->balance($db, $space, $primaryPoolId) ?? throw new CatalogRejection('pool_unavailable');
            $primaryMode = PoolMode::from($primaryBalance->mode);

            $eligible = '0';
            $hasUnlimited = false;
            foreach ($poolIds as $poolId) {
                $balance = $poolId === $primaryPoolId ? $primaryBalance : $this->quotas->balance($db, $space, $poolId);
                if ($balance === null) {
                    continue;
                }
                $mode = PoolMode::from($balance->mode);
                if ($mode === PoolMode::Seats) {
                    if ($poolId === $primaryPoolId && count($poolIds) === 1) {
                        $eligible = MinorUnits::max('0', bcsub($balance->granted ?? throw new LogicException('Missing pool capacity.'), bcadd($balance->held, $balance->used, 0), 0));
                    }

                    continue;
                }
                if ($mode === PoolMode::Unlimited) {
                    $hasUnlimited = true;

                    break;
                }
                if ($mode === PoolMode::FiniteGrants) {
                    $eligible = bcadd($eligible, $this->ledger->eligibleOn($db, $space, $poolId, $at), 0);

                    continue;
                }
                $capacityFree = MinorUnits::max('0', bcsub($balance->granted ?? throw new LogicException('Missing pool capacity.'), bcadd($balance->held, $balance->used, 0), 0));
                $eligible = bcadd($eligible, $capacityFree, 0);
            }
            $eligibleValue = $hasUnlimited ? null : $eligible;

            $sublimits = $this->funding->readSublimitsAt($db, $space, $decision, $meter, $at, $query->coveragePath, $binding);
            $monthlyLimit = $sublimits['min_limit'];
            $monthlyRemaining = $sublimits['min_remaining'];
            $available = $eligibleValue;
            if ($monthlyRemaining !== null) {
                $available = $available === null ? $monthlyRemaining : MinorUnits::min($available, $monthlyRemaining);
            }
            if ($decision->limitMinor !== null) {
                $limit = MinorUnits::validate($decision->limitMinor);
                $available = $available === null ? $limit : MinorUnits::min($available, $limit);
            }

            return $result + [
                'mode' => $primaryMode,
                'eligible' => $eligibleValue,
                'available' => $available,
                'monthly_limit' => $monthlyLimit,
                'monthly_remaining' => $monthlyRemaining,
                'binding_window_id' => $sublimits['selected_window_id'],
            ];
        });
    }
}
