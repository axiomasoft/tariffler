<?php

declare(strict_types=1);

namespace Tariffler\Quotas\Usage;

use DateTimeImmutable;
use Illuminate\Database\PostgresConnection;
use Tariffler\Core\Access\DecideAccess;
use Tariffler\Core\Contracts\AuthorityVerifier;
use Tariffler\Core\Data\AccessQuery;
use Tariffler\Core\Data\CommandIdentity;
use Tariffler\Core\Database\CentralConnection;
use Tariffler\Core\Enums\DecisionOutcome;
use Tariffler\Core\Storage\CommandJournal;
use Tariffler\Quotas\Data\ReservationReceipt;
use Tariffler\Quotas\Enums\ReservationState;
use Tariffler\Quotas\Funding\ConfigureFunding;
use Tariffler\Quotas\Funding\GrantLedger;
use Tariffler\Quotas\Funding\MinorUnits;
use Tariffler\Quotas\Storage\QuotaStore;
use Tariffler\Quotas\Storage\UsageStore;

final readonly class ReadUsage
{
    public const string REMAINING = 'remaining';

    public function __construct(
        private CommandJournal $journal,
        private AuthorityVerifier $verifier,
        private DecideAccess $access,
        private ConfigureFunding $funding,
        private GrantLedger $ledger,
        private QuotaStore $quotas,
        private UsageStore $store,
    ) {}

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
            ['binding' => $binding, 'reason' => $reason] = $this->funding->bindingAt($db, $space, $decision, $meter, $at);
            if ($binding === null) {
                return array_replace($result, ['outcome' => DecisionOutcome::Unresolved, 'reason' => $reason]);
            }
            $balance = $this->ledger->remaining($space, $binding->pool_id, $at, $binding->id);
            $limit = $decision->limitMinor;
            if ($limit !== null) {
                $balance['available'] = $balance['available'] === null ? $limit
                    : MinorUnits::min(MinorUnits::validate($balance['available']), MinorUnits::validate($limit));
            }

            return $result + $balance;
        });
    }
}
