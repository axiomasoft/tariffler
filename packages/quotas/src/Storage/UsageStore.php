<?php

declare(strict_types=1);

namespace Tariffler\Quotas\Storage;

use Closure;
use DateTimeImmutable;
use Illuminate\Database\PostgresConnection;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Str;
use InvalidArgumentException;
use LogicException;
use stdClass;
use Tariffler\Core\Access\AuthorityHeads;
use Tariffler\Core\Access\DecideAccess;
use Tariffler\Core\Catalog\CatalogRejection;
use Tariffler\Core\Contracts\AuthorityVerifier;
use Tariffler\Core\Data\AccessQuery;
use Tariffler\Core\Data\AuthorityProof;
use Tariffler\Core\Data\CanonicalJson;
use Tariffler\Core\Data\CommandEffect;
use Tariffler\Core\Data\CommandIdentity;
use Tariffler\Core\Data\CommandReceipt;
use Tariffler\Core\Data\CoverageDecision;
use Tariffler\Core\Data\Ref;
use Tariffler\Core\Database\CentralConnection;
use Tariffler\Core\Enums\CommandResultCode;
use Tariffler\Core\Enums\DecisionOutcome;
use Tariffler\Core\Enums\DecisionReason;
use Tariffler\Core\Storage\CatalogStore;
use Tariffler\Core\Storage\CommandJournal;
use Tariffler\Quotas\Contracts\UsageTransitionGuard;
use Tariffler\Quotas\Data\AllocationResult;
use Tariffler\Quotas\Data\BillingRouteProof;
use Tariffler\Quotas\Data\PreparedCommit;
use Tariffler\Quotas\Data\PreparedReservation;
use Tariffler\Quotas\Data\PreparedReserveCommand;
use Tariffler\Quotas\Data\PreparedSettleCommand;
use Tariffler\Quotas\Data\ReservationReceipt;
use Tariffler\Quotas\Data\UsageFact;
use Tariffler\Quotas\Enums\ReservationState;
use Tariffler\Quotas\Funding\MinorUnits;
use WeakMap;

/**
 * @internal
 *
 * @phpstan-import-type Consent from QuotaStore
 * @phpstan-import-type Grant from QuotaStore
 * @phpstan-import-type Balance from QuotaStore
 *
 * @phpstan-type Reservation stdClass&object{id: string, space_id: string, source_ref: string, operation_key: string, work_ref: string, snapshot_id: string, state: string, lease_until: string, fence: int, state_version: int, dispatch_attempt: ?string}
 * @phpstan-type Part array{rank?: ?int, role?: string, grant_expires_at?: ?string, grant_version?: ?string, ancestor_binding_window_ids?: list<string>, meter_id: string, pool_id: ?string, grant_id: ?string, binding_window_id: ?string, consent_window_id: ?string, included_max: numeric-string, billable_max: numeric-string}
 * @phpstan-type StoredPart stdClass&object{id: ?string, pool_id: ?string, grant_id: ?string, binding_window_id: ?string, consent_window_id: ?string, included_max: numeric-string, billable_max: numeric-string}
 * @phpstan-type Window stdClass&object{space_id: string, id: string, export_partition: string, period_ref: string,
 *     starts_at: string, ends_at: string, status: string, basis_refs: string, required_inputs: string,
 *     seller_ref: ?string, environment: ?string, billium_source_ref: ?string, generation: int, dirty: bool,
 *     sealed_out_through: ?numeric-string, input_watermark_at: ?string, series_revision_digest: ?string, out_through?: ?numeric-string}
 * @phpstan-type Snapshot stdClass&object{id: string, space_id: string, query: object{beneficiary: stdClass, context: ?string, feature: string, seller: ?stdClass, environment: ?string, coverage_path?: ?string},
 *     coverage: stdClass&object{included_basis?: ?stdClass}, admitted_until: string, meter: object{id: string, unit: string}, binding_id: string,
 *     included_max: numeric-string, billable_max: numeric-string, consent?: object{id: string, billing_route_version: string, cap_minor: numeric-string,
 *     overage_basis_ref: stdClass, payer_ref: stdClass}, consent_window_limit?: numeric-string, commercial_mapping?: stdClass, commercial_window_id?: string,
 *     period_ref: string, original_basis_ref: string,
 *     windows: list<object{id: string, starts_at: string, ends_at: string}>, binding_windows?: list<string>, record_part?: StoredPart, allocator_version: string}
 * @phpstan-type LockedParts array{pools: array<string, Balance>, bindings: array<string, object{limit_minor: numeric-string, held: numeric-string, used: numeric-string}>,
 *     grants: array<string, Grant>, consents: array<string, object{cap_minor: numeric-string, held: numeric-string, used: numeric-string}>}
 */
final readonly class UsageStore
{
    use IssuesPreparedCommands;

    public function __construct(
        private QuotaStore $quotas,
        private AuthorityHeads $authority,
        private CommandJournal $journal,
        private ?UsageTransitionGuard $guard = null,
    ) {
        $this->issued = new WeakMap;
    }

    public function table(PostgresConnection $db, string $table, string $space): Builder
    {
        return $db->table($table)->useWritePdo()->where('space_id', $space);
    }

    public function outsideTransaction(): PostgresConnection
    {
        $direct = CentralConnection::database(direct: true);
        if (CentralConnection::database()->transactionLevel() > 0 || $direct->transactionLevel() > 0) {
            throw new LogicException('Usage commands require an independent commit.');
        }

        return $direct;
    }

    /**
     * Phase 1 (Tx0): verify authority, check idempotency, and qualify billing routes outside any transaction.
     *
     * @param  (Closure(PostgresConnection, CommandIdentity, AccessQuery, AuthorityProof, string): array{?string, ?BillingRouteProof})|null  $qualify
     */
    public function prepareReserve(
        AuthorityVerifier $verifier,
        CommandIdentity $identity,
        AccessQuery $query,
        string $meter,
        string $maximum,
        ?Closure $qualify = null,
    ): PreparedReserveCommand {
        $direct = $this->outsideTransaction();
        $meter = self::uuid($meter);
        $maximum = MinorUnits::validate($maximum);
        [$proof, $previous] = $this->prepareAuthority($verifier, $identity, $query, 'reserve_usage',
            self::context($query) + ['meter_id' => $meter, 'maximum' => $maximum]);
        if ($previous !== null) {
            return $this->issue(new PreparedReserveCommand($identity, $query, $meter, $maximum, $proof, receipt: new ReservationReceipt($previous)));
        }
        [$consentId, $capability] = ($maximum === '0' || $qualify === null)
            ? [null, null]
            : $qualify($direct, $identity, $query, $proof, $meter);

        return $this->issue(new PreparedReserveCommand($identity, $query, $meter, $maximum, $proof, $consentId, $capability));
    }

    /**
     * Phase 2 (Host TX): atomically hold quota inside the caller's active PostgreSQL transaction.
     *
     * @param  Closure(PostgresConnection, PreparedReservation): CommandEffect  $reserveLocked
     */
    public function executePreparedReserve(
        PostgresConnection $db,
        PreparedReservation $prepared,
        Closure $reserveLocked,
    ): ReservationReceipt {
        $this->requireIssued($prepared);

        return new ReservationReceipt($this->runRevisionInTransaction(
            $db, $prepared->identity, $prepared->query, $prepared->proof, $prepared->receipt?->command,
            static function (PostgresConnection $tx) use ($reserveLocked, $prepared): CommandEffect {
                try {
                    return $tx->transaction(fn (): CommandEffect => $reserveLocked($tx, $prepared));
                } catch (CatalogRejection $rejection) {
                    return self::reject($rejection->getMessage());
                }
            },
        ));
    }

    /**
     * Phase 1 (Tx0): authorize settlement outside any host transaction.
     */
    public function prepareCommit(
        AuthorityVerifier $verifier,
        CommandIdentity $identity,
        AccessQuery $query,
        string $reservationId,
        UsageFact $fact,
    ): PreparedSettleCommand {
        $this->outsideTransaction();
        if ($fact->revision !== 1 || $fact->source->key() !== $identity->source->key()) {
            throw new InvalidArgumentException('Initial usage requires revision one from the command source.');
        }
        $reservationId = self::uuid($reservationId);
        [$proof, $previous] = $this->prepareAuthority($verifier, $identity, $query, 'settle_usage',
            self::context($query) + ['reservation_id' => $reservationId, 'fact' => $fact->input()]);

        return $this->issue(new PreparedSettleCommand($identity, $query, $reservationId, $fact, $proof, receipt: $previous));
    }

    /**
     * Phase 2 (Host TX): settle reservation usage atomically inside the caller's active PostgreSQL transaction.
     *
     * @param  Closure(PostgresConnection, PreparedCommit): CommandEffect  $commitLocked
     */
    public function executePreparedCommit(
        PostgresConnection $db,
        PreparedCommit $prepared,
        Closure $commitLocked,
    ): AllocationResult {
        $this->requireIssued($prepared);

        return new AllocationResult($this->runRevisionInTransaction(
            $db, $prepared->identity, $prepared->query, $prepared->proof, $prepared->receipt,
            fn (PostgresConnection $tx): CommandEffect => $commitLocked($tx, $prepared),
        ));
    }

    /** @param Closure(PostgresConnection, int): CommandEffect $write */
    public function runRevisionInTransaction(
        PostgresConnection $db, CommandIdentity $identity, AccessQuery $query, ?AuthorityProof $proof,
        ?CommandReceipt $immediate, Closure $write,
    ): CommandReceipt {
        if ($db->transactionLevel() < 1) {
            throw new LogicException('Prepared execution requires an active host transaction.');
        }
        if ($proof === null || ($immediate?->resultCode === CommandResultCode::Rejected && ! $immediate->replayed)) {
            return $immediate ?? throw new LogicException('Missing prepared authority proof.');
        }
        $authorize = function (PostgresConnection $tx) use ($identity, $query, $proof): int {
            $epoch = $this->quotas->policyEpoch($tx, $identity->space->externalId, lock: true);
            if (($failure = $this->checkProof($tx, $identity, $query, $proof, lock: true)) !== null) {
                throw new CatalogRejection($failure->value);
            }

            return $epoch;
        };
        try {
            if ($immediate !== null) {
                $authorize($db);

                return $immediate;
            }
            $receipt = $this->journal->runInTransaction($db, $identity, function (PostgresConnection $tx) use ($write, $authorize, $identity, $query, $proof): CommandEffect {
                $epoch = $authorize($tx);
                $result = $write($tx, $epoch);
                if (($failure = $this->checkProof($tx, $identity, $query, $proof)) !== null) {
                    throw new CatalogRejection($failure->value);
                }

                return $result;
            });
            if ($receipt->replayed || $receipt->resultCode === CommandResultCode::IdempotencyConflict) {
                $authorize($db);
            }

            return $receipt;
        } catch (CatalogRejection $rejection) {
            return self::refused($db, $identity, $rejection->getMessage())->command;
        }
    }

    public static function uuid(string $id): string
    {
        if (! Str::isUuid($id)) {
            throw new InvalidArgumentException('Usage commands require a UUID for the resource ID.');
        }

        return strtolower($id);
    }

    /** @param array<string, mixed> $payload */
    public static function matchIdentity(CommandIdentity $identity, AccessQuery $query, string $kind, array $payload): void
    {
        self::uuid($query->space->externalId);
        $expected = CommandIdentity::fromPayload($query->space, $identity->source, $kind, $identity->operationKey, $payload);
        if ($query->knownAt !== null || $query->knownEpoch !== null || $identity->space->key() !== $query->space->key()
            || $identity->kind !== $kind || ! hash_equals($expected->inputDigest, $identity->inputDigest)) {
            throw new InvalidArgumentException('Usage commands require current knowledge and an identity for the exact payload.');
        }
    }

    /** @return array<string, mixed> */
    public static function context(AccessQuery $query): array
    {
        return [
            'actor' => $query->actor, 'beneficiary' => $query->beneficiary, 'feature' => $query->featureKey,
            'context' => $query->serviceContext, 'seller' => $query->seller, 'environment' => $query->environment,
            'effective_at' => $query->effectiveAt === null ? null : CatalogStore::timestamp($query->effectiveAt),
        ] + ($query->coveragePath === null ? [] : ['coverage_path' => $query->coveragePath]);
    }

    public static function currentQuery(AccessQuery $query): AccessQuery
    {
        return new AccessQuery(
            $query->space, $query->actor, $query->beneficiary, $query->featureKey, $query->serviceContext,
            seller: $query->seller, environment: $query->environment, coveragePath: $query->coveragePath,
        );
    }

    /** @param Snapshot $snapshot */
    public static function sameSubject(AccessQuery $query, stdClass $snapshot): bool
    {
        $original = $snapshot->query;

        return CanonicalJson::encode($query->beneficiary) === CanonicalJson::encode($original->beneficiary)
            && $query->serviceContext === $original->context && $query->featureKey === $original->feature
            && CanonicalJson::encode($query->seller) === CanonicalJson::encode($original->seller)
            && $query->environment === $original->environment
            && $query->coveragePath === ($original->coverage_path ?? null);
    }

    /** @param array<string, mixed> $input */
    public function authorizeRevision(
        AuthorityVerifier $verifier, CommandIdentity $identity, AccessQuery $query, string $action, array $input,
    ): AuthorityProof|CommandReceipt {
        [$proof, $denied] = $this->verifyAuthority($verifier, $identity, $query, $action, $input);

        return $denied ?? $proof;
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array{AuthorityProof, ?CommandReceipt}
     */
    public function prepareAuthority(AuthorityVerifier $verifier, CommandIdentity $identity, AccessQuery $query, string $action, array $input): array
    {
        [$proof, $denied] = $this->verifyAuthority($verifier, $identity, $query, $action, $input);

        return [$proof, $denied ?? $this->journal->lookup($identity)];
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array{AuthorityProof, ?CommandReceipt}
     */
    private function verifyAuthority(AuthorityVerifier $verifier, CommandIdentity $identity, AccessQuery $query, string $action, array $input): array
    {
        $direct = $this->outsideTransaction();
        self::matchIdentity($identity, $query, $action, $input);
        $proof = $verifier->verify($query, $action, $identity->operationKey);
        $failure = $this->checkProof($direct, $identity, $query, $proof);

        return [$proof, $failure === null ? null : self::refused($direct, $identity, $failure)->command];
    }

    /**
     * @param  Closure(PostgresConnection): void  $lockChain
     * @param  Closure(PostgresConnection, int): CommandEffect  $write
     */
    public function runRevision(
        CommandIdentity $identity, AccessQuery $query, AuthorityProof $proof, Closure $lockChain, Closure $write,
    ): CommandReceipt {
        $space = $identity->space->externalId;
        try {
            return $this->journal->run($identity, function (PostgresConnection $db) use ($identity, $query, $proof, $space, $lockChain, $write): CommandEffect {
                $lockChain($db);
                $epoch = $this->quotas->policyEpoch($db, $space, lock: true);
                $failure = $this->checkProof($db, $identity, $query, $proof, lock: true);
                if ($failure !== null) {
                    throw new CatalogRejection($failure->value);
                }

                $result = $write($db, $epoch);
                if (($failure = $this->checkProof($db, $identity, $query, $proof)) !== null) {
                    throw new CatalogRejection($failure->value);
                }

                return $result;
            });
        } catch (CatalogRejection $rejection) {
            return self::refused($this->outsideTransaction(), $identity, $rejection->getMessage())->command;
        }
    }

    public function lockFact(PostgresConnection $db, string $space, Ref $source, string $factId): void
    {
        $key = CanonicalJson::encode([$space, $source, $factId]);
        $db->selectOne('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', [$key], false);
    }

    /** @return array<string, mixed> */
    public static function coverageKey(CoverageDecision $decision): array
    {
        return [
            'assignment_id' => $decision->assignmentId, 'assignment_revision_id' => $decision->assignmentRevisionId,
            'plan_version_id' => $decision->planVersionId, 'term_id' => $decision->termId, 'origin_version_id' => $decision->originVersionId,
            'scope_ref' => $decision->scopeRef, 'selector' => $decision->coverageSelector, 'funding_mode' => $decision->fundingMode?->value,
            'included_basis' => $decision->includedFunding, 'overage_basis' => $decision->overageFunding, 'payer' => $decision->payerRef,
            'rule_state' => $decision->ruleState?->value, 'limit' => $decision->limitMinor,
        ];
    }

    public static function sameCoverage(CoverageDecision $original, CoverageDecision $current): bool
    {
        return $current->outcome === DecisionOutcome::Allow
            && CanonicalJson::encode(self::coverageKey($original)) === CanonicalJson::encode(self::coverageKey($current));
    }

    /**
     * @param  Consent  $consent
     * @return array<string, mixed>
     */
    public static function consentSnapshot(stdClass $consent): array
    {
        $snapshot = array_intersect_key((array) $consent, array_flip([
            'id', 'consent_key', 'revision', 'bucket_key', 'agreement_revision', 'billing_route_version', 'mode',
            'unit', 'cap_minor', 'calendar_version', 'evidence_digest', 'valid',
        ]));

        return $snapshot + [
            'overage_basis_ref' => Ref::fromKey($consent->overage_basis_ref), 'payer_ref' => Ref::fromKey($consent->payer_ref),
            'signer_ref' => Ref::fromKey($consent->signer_ref), 'agreement_ref' => Ref::fromKey($consent->agreement_ref),
            'component_ref' => Ref::fromKey($consent->component_ref), 'price_ref' => Ref::fromKey($consent->price_ref),
            'calendar_ref' => Ref::fromKey($consent->calendar_ref), 'evidence_ref' => Ref::fromKey($consent->evidence_ref),
        ];
    }

    /**
     * @param  Consent  $consent
     * @param  Window  $window
     * @param  array<string, mixed>  $mapping
     */
    public static function commercialMapping(stdClass $consent, stdClass $window, array $mapping, Ref $subject): stdClass
    {
        return (object) ([
            'agreementRef' => Ref::fromKey($consent->agreement_ref), 'agreementRevision' => $consent->agreement_revision,
            'componentRef' => Ref::fromKey($consent->component_ref), 'priceRef' => Ref::fromKey($consent->price_ref),
            'periodRef' => $window->period_ref, 'periodStart' => $window->starts_at, 'periodEnd' => $window->ends_at,
            'routeVersion' => $consent->billing_route_version, 'consentValid' => $consent->valid,
        ] + $mapping + ['subjectRef' => $subject]);
    }

    public function checkProof(
        PostgresConnection $db, CommandIdentity $identity, AccessQuery $query, AuthorityProof $proof, bool $lock = false,
    ): ?DecisionReason {
        if (! AuthorityHeads::binds($proof, $query, $identity->kind, $identity->operationKey)) {
            return DecisionReason::AuthorityUnavailable;
        }
        foreach ($proof->evidences as $evidence) {
            if (! hash_equals($identity->inputDigest, $evidence->digest ?? '')) {
                return DecisionReason::AuthorityUnavailable;
            }
        }

        return $this->authority->check(
            $db, $identity->space->externalId, $proof->evidences, $identity->kind, CommandJournal::now($db), lock: $lock,
        );
    }

    public static function refused(PostgresConnection $db, CommandIdentity $identity, DecisionReason|string $reason): ReservationReceipt
    {
        $outcome = $reason instanceof DecisionReason ? DecideAccess::failure($reason)->outcome : null;

        return new ReservationReceipt(new CommandReceipt(
            $identity->space->externalId, $identity->source, $identity->kind, $identity->operationKey, $identity->inputDigest,
            CommandResultCode::Rejected, false, null,
            ['reason' => $reason instanceof DecisionReason ? $reason->value : $reason, 'outcome' => $outcome?->value],
            CommandJournal::now($db),
        ));
    }

    public static function reject(string $reason, ?DecisionOutcome $outcome = null): CommandEffect
    {
        return new CommandEffect(CommandResultCode::Rejected, body: ['reason' => $reason, 'outcome' => $outcome?->value]);
    }

    /**
     * @param  non-empty-list<Ref>  $bases
     * @return list<Window>
     */
    public function lockWindows(PostgresConnection $db, string $space, array $bases, DateTimeImmutable $at, bool $exclusive = false): array
    {
        $instant = CatalogStore::timestamp($at);
        $query = $this->table($db, 'trf_stream_windows', $space)->where('starts_at', '<=', $instant)->where('ends_at', '>', $instant);
        $query->where(function (Builder $query) use ($bases): void {
            foreach ($bases as $basis) {
                $query->orWhereJsonContains('basis_refs', [$basis->key()]);
                $query->orWhereJsonContains('basis_refs', [json_decode($basis->key(), flags: JSON_THROW_ON_ERROR)]);
            }
        });

        /** @var list<Window> */
        return $query->orderBy('id')->lock($exclusive ? 'for no key update' : 'for share')->get()->all();
    }

    /**
     * @param  list<Window>  $windows
     * @return list<Window>
     */
    public static function workWindows(array $windows, Ref $included, ?Ref $paid): array
    {
        $includedFound = false;
        $paidFound = $paid === null;
        $work = [];
        foreach ($windows as $window) {
            /** @var list<string|stdClass> $refs */
            $refs = json_decode($window->basis_refs, flags: JSON_THROW_ON_ERROR);
            $keys = array_map(static fn (string|stdClass $ref): string => is_string($ref) ? $ref : CanonicalJson::encode($ref), $refs);
            $hasIncluded = in_array($included->key(), $keys, true);
            $hasPaid = $paid !== null && in_array($paid->key(), $keys, true);
            $includedFound = $includedFound || $hasIncluded;
            $paidFound = $paidFound || $hasPaid;
            if ($hasIncluded || $hasPaid) {
                $work[] = $window;
            }
        }

        return $includedFound && $paidFound ? $work : [];
    }

    /** @return list<Window> */
    public function lockReservationWindows(PostgresConnection $db, string $space, string $id, bool $exclusive = false): array
    {
        $work = $this->table($db, 'trf_window_work', $space)->where('reservation_id', $id)->select('stream_window_id');

        /** @var list<Window> */
        return $this->table($db, 'trf_stream_windows', $space)->whereIn('id', $work)->orderBy('id')
            ->lock($exclusive ? 'for no key update' : 'for share')->get()->all();
    }

    /**
     * @param  Snapshot  $snapshot
     * @return list<Window>
     */
    public function lockSnapshotWindows(PostgresConnection $db, string $space, stdClass $snapshot): array
    {
        /** @var list<Window> */
        return $this->table($db, 'trf_stream_windows', $space)->whereIn('id', array_column($snapshot->windows, 'id'))
            ->orderBy('id')->lock('for no key update')->get()->all();
    }

    /** @param list<Window> $windows */
    public function reopenWindows(PostgresConnection $db, string $space, array $windows): void
    {
        $query = $this->table($db, 'trf_stream_windows', $space)->whereIn('id', array_column($windows, 'id'))
            ->where('status', 'sealed');
        self::guardedUpdate($query, ['status' => 'open'], $this->guard === null ? null : $this->guard->reopenWindows(...));
    }

    /** @return Reservation|null */
    public function reservation(PostgresConnection $db, string $space, string $id, bool $lock = false): ?stdClass
    {
        $query = $this->table($db, 'trf_reservations', $space)->where('id', $id);
        if ($lock) {
            $query->lock('for no key update');
        }

        /** @var Reservation|null */
        return $query->first();
    }

    /**
     * @param  Reservation  $row
     * @param  array{dispatch_attempt?: ?string, lease_until?: string}  $changes
     * @return Reservation
     */
    public function cas(PostgresConnection $db, stdClass $row, ReservationState $state, array $changes = []): stdClass
    {
        $changes = ['state' => $state->value, 'state_version' => $row->state_version + 1, 'fence' => $row->fence + 1] + $changes;
        $query = $this->table($db, 'trf_reservations', $row->space_id)->where([
            'id' => $row->id, 'state' => $row->state, 'state_version' => $row->state_version, 'fence' => $row->fence,
        ]);
        $updated = self::guardedUpdate($query, $changes, $this->guard === null ? null : $this->guard->casReservation(...));
        if ($updated !== 1) {
            throw new LogicException('The locked reservation changed before CAS.');
        }

        $row->state = $changes['state'];
        $row->state_version = $changes['state_version'];
        $row->fence = $changes['fence'];
        $row->lease_until = $changes['lease_until'] ?? $row->lease_until;
        $row->dispatch_attempt = $changes['dispatch_attempt'] ?? $row->dispatch_attempt;

        return $row;
    }

    /**
     * @param  array<string, mixed>  $changes
     * @param  (Closure(PostgresConnection, Closure(): void): void)|null  $guard
     */
    private static function guardedUpdate(Builder $query, array $changes, ?Closure $guard): int
    {
        if ($guard === null) {
            return $query->update($changes);
        }

        $db = $query->getConnection();
        if (! $db instanceof PostgresConnection || $db->transactionLevel() < 1 || ! $db->getPdo()->inTransaction()) {
            throw new LogicException('A guarded usage transition requires an active PostgreSQL transaction.');
        }
        $pdo = $db->getPdo();
        $xid = $db->scalar('SELECT pg_catalog.pg_current_xact_id()::text');
        $updated = null;
        try {
            $guard($db, static function () use (&$query, $changes, $db, $pdo, $xid, &$updated): void {
                $pending = $query ?? throw new LogicException('The usage update is no longer available.');
                $query = null;
                if (
                    $db->getPdo() !== $pdo
                    || ! $pdo->inTransaction()
                    || $db->scalar('SELECT pg_catalog.pg_current_xact_id()::text') !== $xid
                ) {
                    throw new LogicException('The usage transaction changed before the update.');
                }
                $updated = $pending->update($changes);
            });
        } finally {
            // Revoke a retained callback even if the guard declined or threw before the update.
            $query = null;
        }

        return $updated ?? throw new LogicException('The guard did not execute the usage update.');
    }

    /**
     * @param  Reservation  $row
     * @return array<string, mixed>
     */
    public static function stateBody(stdClass $row): array
    {
        return [
            'state' => $row->state, 'snapshot_id' => $row->snapshot_id, 'lease_until' => $row->lease_until,
            'fence' => $row->fence, 'state_version' => $row->state_version, 'attempt' => $row->dispatch_attempt,
        ];
    }

    /**
     * @param  Reservation  $row
     * @return Snapshot
     */
    public function snapshot(PostgresConnection $db, stdClass $row): stdClass
    {
        return $this->snapshotById($db, $row->space_id, $row->snapshot_id);
    }

    /** @return Snapshot */
    public function snapshotById(PostgresConnection $db, string $space, string $id): stdClass
    {
        /** @var object{body: string, digest: string} $row */
        $row = $this->table($db, 'trf_decision_snapshots', $space)->where('id', $id)->sole(['body', 'digest']);
        /** @var Snapshot */
        $snapshot = CanonicalJson::decodeStoredObject($row->body);
        if (! hash_equals($row->digest, hash('sha256', CanonicalJson::encodeStoredObject($snapshot)))) {
            throw new LogicException('The original usage snapshot does not match its digest.');
        }

        return $snapshot;
    }

    /** @param array<string, mixed> $snapshot */
    public function storeSnapshot(
        PostgresConnection $db, string $space, DateTimeImmutable $at, int $epoch, Ref $basis, string $period, array $snapshot,
    ): string {
        $id = (string) Str::uuid();
        $position = [
            'space_id' => $space, 'id' => $id, 'format_version' => 1, 'effective_at' => CatalogStore::timestamp($at),
            'known_seq' => $epoch, 'original_basis_ref' => $basis->key(), 'period_ref' => $period,
        ];
        $body = CanonicalJson::encodeStoredObject((object) (['known_seq' => (string) $epoch] + $position + $snapshot));
        $db->table('trf_decision_snapshots')->insert($position + ['body' => $body, 'digest' => hash('sha256', $body)]);

        return $id;
    }

    /**
     * @param  non-empty-list<Window>  $windows
     * @param  array<string, mixed>  $snapshot
     * @param  list<Part>  $parts
     * @param  numeric-string  $included
     * @param  numeric-string  $billable
     * @param  list<string>  $bindingWindowIds
     */
    public function hold(
        PostgresConnection $db, CommandIdentity $identity, DateTimeImmutable $at, int $epoch, Ref $basis,
        string $period, array $windows, array $snapshot, array $parts, DateTimeImmutable $lease, string $included, string $billable,
        array $bindingWindowIds = [],
    ): CommandEffect {
        $space = $identity->space->externalId;
        $snapshotId = $this->storeSnapshot($db, $space, $at, $epoch, $basis, $period, $snapshot);
        $id = (string) Str::uuid();
        $reservation = [
            'space_id' => $space, 'id' => $id, 'source_ref' => $identity->source->key(), 'operation_key' => $identity->operationKey,
            'work_ref' => $identity->operationKey, 'snapshot_id' => $snapshotId, 'state' => ReservationState::Held->value,
            'lease_until' => CatalogStore::timestamp($lease), 'fence' => 1, 'state_version' => 1, 'dispatch_attempt' => null,
        ];
        $db->table('trf_reservations')->insert($reservation);
        $db->table('trf_window_work')->insert(array_map(
            static fn (stdClass $window): array => ['space_id' => $space, 'stream_window_id' => $window->id, 'reservation_id' => $id],
            $windows,
        ));
        $partsHeldByWindow = [];
        foreach ($parts as $ordinal => $part) {
            $row = QuotaStore::row($space, $part + ['reservation_id' => $id, 'ordinal' => $ordinal + 1]);
            $row['ancestor_binding_window_ids'] = CanonicalJson::encode($part['ancestor_binding_window_ids'] ?? []);
            $db->table('trf_reservation_parts')->insert($row);
            /** @var StoredPart $stored */
            $stored = (object) $row;
            $this->move($db, $space, $stored, $identity->source, $at, 'reserve', $part['included_max'], $part['billable_max'], '0');
            if ($part['binding_window_id'] !== null && $part['included_max'] !== '0') {
                $partsHeldByWindow[$part['binding_window_id']] = bcadd($partsHeldByWindow[$part['binding_window_id']] ?? '0', $part['included_max'], 0);
            }
        }
        if ($bindingWindowIds !== [] && $included !== '0') {
            $this->applyBindingWindowDeltas($db, $space, $identity->source, $at, 'reserve', $id, $bindingWindowIds, $partsHeldByWindow, [], $included, '0');
        }

        return new CommandEffect(ref: $id, body: self::stateBody((object) $reservation) + [
            'included_max' => $included, 'billable_max' => $billable,
        ]);
    }

    /** @param Reservation $row */
    public function returnHold(PostgresConnection $db, stdClass $row, Ref $source, string $kind): void
    {
        $space = $row->space_id;
        $parts = $this->parts($db, $space, $row->id);
        $snapshot = $this->snapshot($db, $row);
        $bindingWindowIds = self::snapshotBindingWindows($snapshot);
        ['grants' => $grants] = $this->lockParts($db, $space, $parts, $bindingWindowIds);
        $at = CommandJournal::now($db);
        /** @var numeric-string $totalHeldDelta */
        $totalHeldDelta = '0';
        /** @var array<string, numeric-string> $partsHeldByWindow */
        $partsHeldByWindow = [];
        foreach (array_reverse($parts) as $part) {
            $grant = $part->grant_id !== null ? ($grants[$part->grant_id] ?? null) : null;
            $expired = self::closed($grant, $at);
            $heldDelta = bcsub('0', $part->included_max, 0);
            $this->move($db, $space, $part, $source, $at, $kind, $heldDelta,
                bcsub('0', $part->billable_max, 0), $expired ? $part->included_max : '0');
            if ($part->pool_id !== null && $part->included_max !== '0') {
                $totalHeldDelta = bcadd($totalHeldDelta, $heldDelta, 0);
                if ($part->binding_window_id !== null) {
                    $partsHeldByWindow[$part->binding_window_id] = bcadd($partsHeldByWindow[$part->binding_window_id] ?? '0', $heldDelta, 0);
                }
            }
        }
        if ($bindingWindowIds !== [] && $totalHeldDelta !== '0') {
            $this->applyBindingWindowDeltas($db, $space, $source, $at, $kind, $row->id, $bindingWindowIds, $partsHeldByWindow, [], $totalHeldDelta, '0');
        }
    }

    /** @return list<StoredPart> */
    public function parts(PostgresConnection $db, string $space, string $reservation): array
    {
        /** @var list<StoredPart> */
        return $this->table($db, 'trf_reservation_parts', $space)->where('reservation_id', $reservation)->orderBy('ordinal')->get()->all();
    }

    /**
     * @param  Snapshot  $snapshot
     * @return list<string>
     */
    public static function snapshotBindingWindows(stdClass $snapshot): array
    {
        if (! isset($snapshot->binding_windows)) {
            return [];
        }

        return LockOrder::sortIds(array_values(array_filter($snapshot->binding_windows, 'is_string')));
    }

    /**
     * @param  list<StoredPart>  $parts
     * @param  list<string>  $bindingWindowIds
     * @return LockedParts
     */
    public function lockParts(PostgresConnection $db, string $space, array $parts, array $bindingWindowIds = []): array
    {
        $pools = $this->quotas->lockPools($db, $space, self::resourceIds($parts, 'pool_id'));
        /** @var LockedParts['grants'] $grants */
        $grants = $this->lockResource($db, $space, 'trf_grants', self::resourceIds($parts, 'grant_id'));
        /** @var LockedParts['bindings'] $bindings */
        $bindings = $this->lockResource($db, $space, 'trf_binding_windows', array_merge(self::resourceIds($parts, 'binding_window_id'), $bindingWindowIds));
        /** @var LockedParts['consents'] $consents */
        $consents = $this->lockResource($db, $space, 'trf_consent_windows', self::resourceIds($parts, 'consent_window_id'));

        return compact('pools', 'bindings', 'grants', 'consents');
    }

    /**
     * Apply residual binding-window deltas across all applicable binding windows not already covered by part-level rows.
     *
     * @param  list<string>  $bindingWindowIds
     * @param  array<string, numeric-string>  $partsHeldByWindow
     * @param  array<string, numeric-string>  $partsUsedByWindow
     * @param  numeric-string  $totalHeldDelta
     * @param  numeric-string  $totalUsedDelta
     */
    public function applyBindingWindowDeltas(
        PostgresConnection $db,
        string $space,
        Ref $source,
        DateTimeImmutable $at,
        string $kind,
        string $scopeKey,
        array $bindingWindowIds,
        array $partsHeldByWindow,
        array $partsUsedByWindow,
        string $totalHeldDelta,
        string $totalUsedDelta,
        ?string $revision = null,
    ): void {
        foreach (LockOrder::sortIds($bindingWindowIds) as $winId) {
            $missingHeld = bcsub($totalHeldDelta, $partsHeldByWindow[$winId] ?? '0', 0);
            $missingUsed = bcsub($totalUsedDelta, $partsUsedByWindow[$winId] ?? '0', 0);
            if ($missingHeld === '0' && $missingUsed === '0') {
                continue;
            }
            $row = $this->table($db, 'trf_binding_windows', $space)->where('id', $winId);
            /** @var object{held: numeric-string, used: numeric-string} $current */
            $current = $row->sole(['held', 'used']);
            $row->update([
                'held' => bcadd($current->held, $missingHeld, 0),
                'used' => bcadd($current->used, $missingUsed, 0),
            ]);
            $db->table('trf_movements')->insert([
                'space_id' => $space,
                'effect_key' => $kind.':bw:'.$scopeKey.':'.$winId,
                'kind' => $kind,
                'source_ref' => $source->key(),
                'usage_revision_id' => $revision,
                'reservation_part_id' => null,
                'pool_id' => null,
                'grant_id' => null,
                'binding_window_id' => $winId,
                'consent_window_id' => null,
                'delta_held' => '0',
                'delta_used' => '0',
                'delta_expired' => '0',
                'cap_held_delta' => '0',
                'cap_used_delta' => '0',
                'limit_held_delta' => $missingHeld,
                'limit_used_delta' => $missingUsed,
                'effective_at' => CatalogStore::timestamp($at),
            ]);
        }
    }

    /** @param Grant|null $grant */
    public static function closed(?stdClass $grant, DateTimeImmutable $at): bool
    {
        return $grant !== null && (($grant->expires_at !== null && $at >= new DateTimeImmutable($grant->expires_at))
            || ($grant->voided_at !== null && $at >= new DateTimeImmutable($grant->voided_at)));
    }

    /**
     * @param  list<StoredPart>  $parts
     * @param  'pool_id'|'binding_window_id'|'grant_id'|'consent_window_id'  $field
     * @return list<string>
     */
    private static function resourceIds(array $parts, string $field): array
    {
        return array_values(array_unique(array_filter(array_column($parts, $field))));
    }

    /**
     * @param  list<string>  $ids
     * @return array<string, stdClass>
     */
    private function lockResource(PostgresConnection $db, string $space, string $table, array $ids): array
    {
        return LockOrder::lockByColumn($db, $space, $table, 'id', $ids, 'for no key update');
    }

    /**
     * @param  StoredPart  $part
     * @param  numeric-string  $included
     * @param  numeric-string  $billable
     * @param  numeric-string  $expired
     * @param  numeric-string  $includedUsed
     * @param  numeric-string  $billableUsed
     */
    public function move(
        PostgresConnection $db, string $space, stdClass $part, Ref $source, DateTimeImmutable $at, string $kind,
        string $included, string $billable, string $expired, string $includedUsed = '0', string $billableUsed = '0',
        ?string $revision = null,
    ): void {
        foreach ([
            'trf_pool_balances' => ['pool_id', $part->pool_id, $included, $includedUsed, $expired],
            'trf_grants' => ['id', $part->grant_id, $included, $includedUsed, $expired],
            'trf_binding_windows' => ['id', $part->binding_window_id, $included, $includedUsed, '0'],
            'trf_consent_windows' => ['id', $part->consent_window_id, $billable, $billableUsed, '0'],
        ] as $table => [$key, $id, $held, $used, $closed]) {
            if ($id !== null) {
                $row = $this->table($db, $table, $space)->where($key, $id);
                /** @var object{held: numeric-string, used: numeric-string, expired: numeric-string} $current */
                $current = $row->sole();
                $values = ['held' => bcadd($current->held, $held, 0), 'used' => bcadd($current->used, $used, 0)];
                if ($closed !== '0') {
                    $values['expired'] = bcadd($current->expired, $closed, 0);
                }
                $row->update($values);
            }
        }
        $db->table('trf_movements')->insert([
            'space_id' => $space, 'effect_key' => $kind.':'.($revision === null ? $part->id : $revision.':'.($part->id ?? 'record')),
            'kind' => $kind, 'source_ref' => $source->key(), 'usage_revision_id' => $revision,
            'reservation_part_id' => $part->id, 'pool_id' => $part->pool_id, 'grant_id' => $part->grant_id,
            'binding_window_id' => $part->binding_window_id, 'consent_window_id' => $part->consent_window_id,
            'delta_held' => $included, 'delta_used' => $includedUsed, 'delta_expired' => $expired,
            'cap_held_delta' => $billable, 'cap_used_delta' => $billableUsed,
            'limit_held_delta' => $part->binding_window_id === null ? '0' : $included,
            'limit_used_delta' => $part->binding_window_id === null ? '0' : $includedUsed, 'effective_at' => CatalogStore::timestamp($at),
        ]);
    }
}
