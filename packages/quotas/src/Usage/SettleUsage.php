<?php

declare(strict_types=1);

namespace Tariffler\Quotas\Usage;

use DateTimeImmutable;
use Illuminate\Database\PostgresConnection;
use InvalidArgumentException;
use LogicException;
use stdClass;
use Tariffler\Core\Catalog\CatalogRejection;
use Tariffler\Core\Contracts\AuthorityVerifier;
use Tariffler\Core\Data\AccessQuery;
use Tariffler\Core\Data\CommandEffect;
use Tariffler\Core\Data\CommandIdentity;
use Tariffler\Core\Data\Ref;
use Tariffler\Core\Storage\CatalogStore;
use Tariffler\Core\Storage\CommandJournal;
use Tariffler\Quotas\Contracts\BillingRouteSupport;
use Tariffler\Quotas\Data\AllocationResult;
use Tariffler\Quotas\Data\BillingRouteProof;
use Tariffler\Quotas\Data\PreapprovedBasis;
use Tariffler\Quotas\Data\PreparedCommit;
use Tariffler\Quotas\Data\PreparedRecordCommand;
use Tariffler\Quotas\Data\PreparedSettleCommand;
use Tariffler\Quotas\Data\UsageFact;
use Tariffler\Quotas\Enums\ReservationState;
use Tariffler\Quotas\Funding\ConfigureFunding;
use Tariffler\Quotas\Storage\IssuesPreparedCommands;
use Tariffler\Quotas\Storage\QuotaStore;
use Tariffler\Quotas\Storage\StreamStore;
use Tariffler\Quotas\Storage\UsageRevisions;
use Tariffler\Quotas\Storage\UsageStore;
use WeakMap;

/**
 * @phpstan-import-type Consent from QuotaStore
 * @phpstan-import-type Revision from UsageRevisions
 * @phpstan-import-type Window from UsageStore
 */
final readonly class SettleUsage
{
    use IssuesPreparedCommands;

    public const string SETTLE = 'settle_usage';

    public const string RECORD = 'record_usage';

    private StreamStore $streams;

    /** @var WeakMap<object, array{settlementVersion: ?string, stateVersion: ?int, fence: ?int}> */
    private WeakMap $expectedVersions;

    public function __construct(
        private UsageStore $store,
        private UsageRevisions $revisions,
        private AuthorityVerifier $verifier,
        private CommandJournal $journal,
        private QuotaStore $quotas,
        private ConfigureFunding $funding,
        private ?BillingRouteSupport $billing = null,
        ?StreamStore $streams = null,
    ) {
        $this->issued = new WeakMap;
        $this->expectedVersions = new WeakMap;

        $this->streams = $streams ?? new StreamStore($store);
    }

    /** @return array<string, mixed> */
    public static function settleInput(AccessQuery $query, string $reservation, UsageFact $fact): array
    {
        return UsageStore::context($query) + ['reservation_id' => UsageStore::uuid($reservation), 'fact' => $fact->input()];
    }

    public function settle(
        CommandIdentity $identity,
        AccessQuery $query,
        string $reservation,
        UsageFact $fact,
        ?string $expectedSettlementVersion = null,
        ?int $expectedStateVersion = null,
        ?int $expectedFence = null,
    ): AllocationResult {
        $prepared = $this->prepareSettle(
            $identity,
            $query,
            $reservation,
            $fact,
            $expectedSettlementVersion,
            $expectedStateVersion,
            $expectedFence,
        );

        return new AllocationResult($this->journal->standalone($identity,
            fn (PostgresConnection $db) => $this->executePreparedSettle($db, $prepared)->command));
    }

    public function prepareSettle(
        CommandIdentity $identity,
        AccessQuery $query,
        string $reservation,
        UsageFact $fact,
        ?string $expectedSettlementVersion = null,
        ?int $expectedStateVersion = null,
        ?int $expectedFence = null,
    ): PreparedSettleCommand {
        $prepared = $this->issue($this->store->prepareCommit($this->verifier, $identity, $query, $reservation, $fact));
        $this->expectedVersions[$prepared] = [
            'settlementVersion' => $expectedSettlementVersion,
            'stateVersion' => $expectedStateVersion,
            'fence' => $expectedFence,
        ];

        return $prepared;
    }

    public function executePreparedSettle(PostgresConnection $db, PreparedSettleCommand $prepared): AllocationResult
    {
        return $this->executePreparedCommit($db, $prepared);
    }

    public function prepareCommit(
        CommandIdentity $identity,
        AccessQuery $query,
        string $reservation,
        UsageFact $fact,
        ?string $expectedSettlementVersion = null,
        ?int $expectedStateVersion = null,
        ?int $expectedFence = null,
    ): PreparedCommit {
        return $this->prepareSettle(
            $identity,
            $query,
            $reservation,
            $fact,
            $expectedSettlementVersion,
            $expectedStateVersion,
            $expectedFence,
        );
    }

    public function executePreparedCommit(PostgresConnection $db, PreparedCommit $prepared): AllocationResult
    {
        $this->requireIssued($prepared);
        $expected = $this->expectedVersions[$prepared] ?? [
            'settlementVersion' => null,
            'stateVersion' => null,
            'fence' => null,
        ];

        return $this->store->executePreparedCommit(
            $db,
            $prepared,
            fn (PostgresConnection $tx, PreparedCommit $item): CommandEffect => $this->settleLocked(
                $tx,
                $item->identity->space->externalId,
                $item->query,
                $item->reservationId,
                $item->fact,
                $expected['settlementVersion'],
                $expected['stateVersion'],
                $expected['fence'],
            ),
        );
    }

    private function settleLocked(
        PostgresConnection $db,
        string $space,
        AccessQuery $query,
        string $reservation,
        UsageFact $fact,
        ?string $expectedSettlementVersion = null,
        ?int $expectedStateVersion = null,
        ?int $expectedFence = null,
    ): CommandEffect {
        $windows = $this->store->lockReservationWindows($db, $space, $reservation, exclusive: true);
        $this->store->lockFact($db, $space, $fact->source, $fact->factId);
        $row = $this->store->reservation($db, $space, $reservation, lock: true);
        if ($row === null) {
            return UsageStore::reject('reservation_unavailable');
        }
        $snapshot = $this->store->snapshot($db, $row);
        if (! UsageStore::sameSubject($query, $snapshot)) {
            return UsageStore::reject('reservation_unavailable');
        }
        if ($fact->workRef !== $row->work_ref || $fact->attempt === null || $fact->attempt !== $row->dispatch_attempt
            || ! UsageRevisions::matchesSnapshot($fact, $snapshot)) {
            return UsageStore::reject('conflict');
        }
        if (! $fact->final) {
            throw new CatalogRejection('fact_not_final');
        }
        $digest = UsageRevisions::digest($fact, $snapshot);
        $previous = $this->revisions->revision($db, $space, $fact->source, $fact->factId, 1);
        if ($previous !== null) {
            if ($this->revisions->isGaugeRevision($db, $space, $fact->source, $previous)) {
                return UsageStore::reject('conflict');
            }

            return UsageRevisions::replay($previous, $digest);
        }
        if (self::isReservedGaugeId($fact->factId)) {
            return UsageStore::reject('conflict');
        }
        if (! in_array($row->state, [ReservationState::Dispatching->value, ReservationState::PendingReconciliation->value], true)) {
            return UsageStore::reject('stale');
        }
        if (! SettlePlanner::sameWindowSet($windows, $snapshot->windows)) {
            return UsageStore::reject('stream_window_unavailable');
        }

        $parts = $this->store->parts($db, $space, $reservation);
        $result = $this->revisions->write(
            $db,
            $space,
            $fact,
            $snapshot,
            $digest,
            $parts,
            $reservation,
            reservationRow: $row,
            expectedSettlementVersion: $expectedSettlementVersion,
            expectedStateVersion: $expectedStateVersion,
            expectedFence: $expectedFence,
        );
        $this->store->cas($db, $row, ReservationState::Settled);
        $this->streams->recordRevision($db, $space, $windows, $fact, $snapshot, $result);

        return $result;
    }

    /** @return array<string, mixed> */
    public static function recordInput(AccessQuery $query, PreapprovedBasis $basis, UsageFact $fact): array
    {
        return UsageStore::context($query) + ['approval' => (array) $basis, 'fact' => $fact->input()];
    }

    public function record(CommandIdentity $identity, AccessQuery $query, PreapprovedBasis $basis, UsageFact $fact): AllocationResult
    {
        $prepared = $this->prepareRecord($identity, $query, $basis, $fact);

        return new AllocationResult($this->journal->standalone($identity,
            fn (PostgresConnection $db) => $this->executePreparedRecord($db, $prepared)->command));
    }

    public function prepareRecord(CommandIdentity $identity, AccessQuery $query, PreapprovedBasis $basis, UsageFact $fact): PreparedRecordCommand
    {
        $direct = $this->store->outsideTransaction();
        self::validateFact($identity, $fact);
        [$proof, $previous] = $this->store->prepareAuthority($this->verifier, $identity, $query, self::RECORD,
            self::recordInput($query, $basis, $fact));
        $space = $identity->space->externalId;
        $capability = null;
        if ($previous === null && $basis->allowsPostpaidWithoutReservation && ! $basis->requiresHardLimit && $fact->final && ! self::isReservedGaugeId($fact->factId)
            && $this->revisions->revision($direct, $space, $fact->source, $fact->factId, 1) === null) {
            $capability = $this->qualifyRecord($direct, $space, $basis, $fact);
        }

        return $this->issue(new PreparedRecordCommand($identity, $query, $proof, $basis, $fact, $capability,
            $previous === null ? null : new AllocationResult($previous)));
    }

    public function executePreparedRecord(PostgresConnection $db, PreparedRecordCommand $prepared): AllocationResult
    {
        $this->requireIssued($prepared);

        return new AllocationResult($this->store->runRevisionInTransaction(
            $db, $prepared->identity, $prepared->query, $prepared->proof, $prepared->immediateResult?->command,
            fn (PostgresConnection $tx, int $epoch) => $this->recordLocked($tx, $prepared->identity->space->externalId,
                $prepared->query, $prepared->basis, $prepared->fact, $epoch, $prepared->capability),
        ));
    }

    /** @internal Runs after authorization and billing qualification, with the gauge window gate held when provided.
     * @param  Window|null  $gaugeWindow
     */
    public function recordLocked(
        PostgresConnection $db, string $space, AccessQuery $query, PreapprovedBasis $basis, UsageFact $fact, int $epoch,
        ?BillingRouteProof $capability, ?stdClass $gaugeWindow = null, ?Ref $gaugeBasis = null,
    ): CommandEffect {
        $previous = $this->revisions->revision($db, $space, $fact->source, $fact->factId, 1);
        if ($previous !== null) {
            return $this->replayRecord($db, $space, $query, $basis, $fact, $previous);
        }
        if ($gaugeWindow === null && self::isReservedGaugeId($fact->factId)) {
            return UsageStore::reject('conflict');
        }
        if (! $basis->allowsPostpaidWithoutReservation || $basis->requiresHardLimit) {
            return UsageStore::reject('reservation_required');
        }
        if (! $fact->final) {
            throw new CatalogRejection('fact_not_final');
        }
        if ($fact->snapshotId !== null) {
            return UsageStore::reject('conflict');
        }
        $consent = $this->recordConsent($db, $space, $basis, $fact, $epoch);
        $paidBasis = Ref::fromKey($consent?->overage_basis_ref);
        if ($consent === null || $paidBasis === null || ($gaugeBasis !== null && $paidBasis->key() !== $gaugeBasis->key())) {
            return UsageStore::reject('consent_unavailable');
        }
        $windows = UsageStore::workWindows(
            $gaugeWindow === null ? $this->store->lockWindows($db, $space, [$paidBasis], $fact->from, exclusive: true) : [$gaugeWindow],
            $paidBasis, null,
        );
        if ($gaugeWindow === null) {
            $this->store->lockFact($db, $space, $fact->source, $fact->factId);
            $previous = $this->revisions->revision($db, $space, $fact->source, $fact->factId, 1);
            if ($previous !== null) {
                return $this->replayRecord($db, $space, $query, $basis, $fact, $previous);
            }
        }
        if ($capability === null || $capability->version !== $consent->billing_route_version || $capability->validUntil <= CommandJournal::now($db)) {
            throw new CatalogRejection('billing_route_unqualified');
        }
        if ($windows === []) {
            return UsageStore::reject('stream_window_unavailable');
        }
        foreach ($windows as $window) {
            if ($fact->until > new DateTimeImmutable($window->ends_at)) {
                return UsageStore::reject('fact_outside_window');
            }
        }
        $approvalEpoch = $basis->knownEpoch ?? $epoch;
        $cap = array_values($this->funding->materializeConsentWindows(
            $db, $space, $approvalEpoch, $consent->id, [$fact->from], preserveLimit: true,
        ))[0];
        $window = $windows[0];
        $id = $this->store->storeSnapshot($db, $space, $fact->from, $approvalEpoch, $paidBasis, $window->period_ref, [
            'query' => UsageStore::context($query), 'coverage' => (object) [],
            'meter' => (object) ['id' => $fact->meter, 'unit' => $fact->unit], 'allocator_version' => '1',
            'included_max' => '0', 'billable_max' => $basis->billableMax,
            'approval' => (object) (array) $basis,
            'consent' => UsageStore::consentSnapshot($consent), 'consent_window_limit' => $cap['limit'],
            'commercial_window_id' => $window->id,
            'commercial_mapping' => UsageStore::commercialMapping($consent, $window, $capability->commercialMapping, $query->beneficiary),
            'windows' => $windows, 'record_part' => (object) [
                'id' => null, 'pool_id' => null, 'grant_id' => null, 'binding_window_id' => null, 'consent_window_id' => $cap['id'],
                'included_max' => '0', 'billable_max' => $basis->billableMax,
            ],
        ]);
        $snapshot = $this->store->snapshotById($db, $space, $id);
        $part = $snapshot->record_part ?? throw new LogicException('Record snapshot has no original consent part.');
        $result = $this->revisions->write($db, $space, $fact, $snapshot,
            UsageRevisions::digest($fact, $snapshot, approval: (array) $basis), [$part]);
        if ($gaugeWindow === null) {
            $this->streams->recordRevision($db, $space, $windows, $fact, $snapshot, $result);
        } else {
            $this->streams->publishRevision($db, $space, $windows, $fact, $snapshot, $result);
        }

        return $result;
    }

    /** @param Revision $previous */
    private function replayRecord(
        PostgresConnection $db, string $space, AccessQuery $query, PreapprovedBasis $basis, UsageFact $fact, stdClass $previous,
    ): CommandEffect {
        $snapshot = $this->store->snapshotById($db, $space, $previous->snapshot_id);
        if (! UsageStore::sameSubject($query, $snapshot) || $previous->reservation_id !== null || ! UsageRevisions::matchesSnapshot($fact, $snapshot)
            || $this->revisions->isGaugeRevision($db, $space, $fact->source, $previous)) {
            return UsageStore::reject('conflict');
        }

        return UsageRevisions::replay($previous, UsageRevisions::digest($fact, $snapshot, approval: (array) $basis));
    }

    /** @internal Qualifies the original commercial route before starting an economic transaction. */
    public function qualifyRecord(PostgresConnection $db, string $space, PreapprovedBasis $basis, UsageFact $fact): ?BillingRouteProof
    {
        $consent = $this->recordConsent($db, $space, $basis, $fact, $this->quotas->policyEpoch($db, $space));
        $paidBasis = Ref::fromKey($consent?->overage_basis_ref);
        $price = Ref::fromKey($consent?->price_ref);

        return $paidBasis === null || $price === null ? null : $this->billing?->qualify($paidBasis, $fact->meter, $fact->unit, $price);
    }

    /** @return Consent|null */
    private function recordConsent(PostgresConnection $db, string $space, PreapprovedBasis $basis, UsageFact $fact, int $epoch): ?stdClass
    {
        $approvalEpoch = $basis->knownEpoch ?? $epoch;
        if ($approvalEpoch > $epoch) {
            return null;
        }

        /** @var Consent|null */
        return $this->store->table($db, 'trf_consents', $space)
            ->where(['id' => $basis->consentId, 'meter_id' => UsageStore::uuid($fact->meter), 'unit' => $fact->unit, 'mode' => 'postpaid'])
            ->whereNotNull('price_ref')->whereRaw('known @> ?::bigint AND valid @> tstzrange(?, ?, \'[)\')',
                [$approvalEpoch, CatalogStore::timestamp($fact->from), CatalogStore::timestamp($fact->until)])->first();
    }

    private static function validateFact(CommandIdentity $identity, UsageFact $fact): void
    {
        if ($fact->revision !== 1 || $fact->source->key() !== $identity->source->key()) {
            throw new InvalidArgumentException('Initial usage requires revision one from the command source.');
        }
    }

    private static function isReservedGaugeId(string $factId): bool
    {
        return str_starts_with($factId, UsageFact::GAUGE_PREFIX)
            && preg_match('/^[0-9a-f]{64}$/D', substr($factId, strlen(UsageFact::GAUGE_PREFIX))) === 1;
    }
}
