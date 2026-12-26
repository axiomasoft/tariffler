<?php

declare(strict_types=1);

namespace Tariffler\Quotas\Usage;

use DateTimeImmutable;
use Illuminate\Database\PostgresConnection;
use InvalidArgumentException;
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
use Tariffler\Core\Data\Ref;
use Tariffler\Core\Enums\DecisionOutcome;
use Tariffler\Core\Storage\CatalogStore;
use Tariffler\Core\Storage\CommandJournal;
use Tariffler\Quotas\Console\SweepReservations;
use Tariffler\Quotas\Data\PreparedDispatchCommand;
use Tariffler\Quotas\Data\ReservationReceipt;
use Tariffler\Quotas\Enums\ReservationState;
use Tariffler\Quotas\Funding\ConfigureFunding;
use Tariffler\Quotas\Storage\IssuesPreparedCommands;
use Tariffler\Quotas\Storage\QuotaStore;
use Tariffler\Quotas\Storage\UsageStore;
use WeakMap;

/**
 * @phpstan-import-type Reservation from UsageStore
 * @phpstan-import-type Snapshot from UsageStore
 */
final readonly class DispatchReservation
{
    use IssuesPreparedCommands;

    public const string AUTHORIZE = 'authorize_dispatch';

    public const string RENEW = 'renew_reservation';

    public const string RELEASE = 'release_reservation';

    public const string NO_EFFECT = 'release_no_effect';

    public const string SWEEP = 'sweep_reservation';

    public function __construct(
        private CommandJournal $journal,
        private AuthorityVerifier $verifier,
        private AuthorityHeads $authority,
        private DecideAccess $access,
        private ConfigureFunding $funding,
        private QuotaStore $quotas,
        private UsageStore $store,
    ) {
        $this->issued = new WeakMap;
    }

    /** @return array<string, mixed> */
    public static function input(
        AccessQuery $query, string $reservationId, int $stateVersion, int $fence,
        ?string $attempt = null, ?DateTimeImmutable $leaseUntil = null, ?Ref $noEffect = null,
    ): array {
        if ($stateVersion < 1 || $fence < 1 || ($attempt !== null && (trim($attempt) === '' || str_contains($attempt, "\0") || preg_match('//u', $attempt) !== 1))) {
            throw new InvalidArgumentException('A transition requires positive CAS coordinates and a valid attempt if supplied.');
        }

        return UsageStore::context($query) + [
            'reservation_id' => UsageStore::uuid($reservationId), 'state_version' => (string) $stateVersion, 'fence' => (string) $fence,
            'attempt' => Ref::normalizeId($attempt), 'lease_until' => $leaseUntil === null ? null : CatalogStore::timestamp($leaseUntil),
            'no_effect' => $noEffect,
        ];
    }

    public function authorizeDispatch(
        CommandIdentity $identity, AccessQuery $query, string $reservationId, int $stateVersion, int $fence, string $attempt,
    ): ReservationReceipt {
        return $this->transition($identity, $query, self::AUTHORIZE, $reservationId, $stateVersion, $fence, $attempt);
    }

    public function renew(
        CommandIdentity $identity, AccessQuery $query, string $reservationId, int $stateVersion, int $fence, DateTimeImmutable $leaseUntil,
    ): ReservationReceipt {
        return $this->transition($identity, $query, self::RENEW, $reservationId, $stateVersion, $fence, leaseUntil: $leaseUntil);
    }

    /**
     * After dispatch, the verifier must attest to no effect for the supplied evidence and exact attempt.
     * The no-effect authority is distinct from the authority to cancel a held reservation.
     */
    public function release(
        CommandIdentity $identity, AccessQuery $query, string $reservationId, int $stateVersion, int $fence,
        ?string $attempt = null, ?Ref $noEffect = null,
    ): ReservationReceipt {
        if (($attempt === null) !== ($noEffect === null)) {
            throw new InvalidArgumentException('No-effect release requires both an attempt and evidence reference.');
        }

        return $this->transition($identity, $query, $noEffect === null ? self::RELEASE : self::NO_EFFECT,
            $reservationId, $stateVersion, $fence, $attempt, noEffect: $noEffect);
    }

    public function prepareAuthorize(
        CommandIdentity $identity, AccessQuery $query, string $reservationId, int $stateVersion, int $fence, string $attempt,
    ): PreparedDispatchCommand {
        return $this->prepareDispatch($identity, $query, self::AUTHORIZE, $reservationId, $stateVersion, $fence, $attempt);
    }

    public function prepareRenew(
        CommandIdentity $identity, AccessQuery $query, string $reservationId, int $stateVersion, int $fence, DateTimeImmutable $leaseUntil,
    ): PreparedDispatchCommand {
        return $this->prepareDispatch($identity, $query, self::RENEW, $reservationId, $stateVersion, $fence, leaseUntil: $leaseUntil);
    }

    /**
     * After dispatch, the verifier must attest to no effect for the supplied evidence and exact attempt.
     * The no-effect authority is distinct from the authority to cancel a held reservation.
     */
    public function prepareRelease(
        CommandIdentity $identity, AccessQuery $query, string $reservationId, int $stateVersion, int $fence,
        ?string $attempt = null, ?Ref $noEffect = null,
    ): PreparedDispatchCommand {
        if (($attempt === null) !== ($noEffect === null)) {
            throw new InvalidArgumentException('No-effect release requires both an attempt and evidence reference.');
        }

        return $this->prepareDispatch($identity, $query, $noEffect === null ? self::RELEASE : self::NO_EFFECT,
            $reservationId, $stateVersion, $fence, $attempt, noEffect: $noEffect);
    }

    /** @internal This clock-driven command grants no send permission and needs no external calls. */
    public function escalateExpiredDispatch(
        string $space, string $reservationId, int $stateVersion, int $fence, ReservationState $expected,
    ): ReservationReceipt {
        $id = UsageStore::uuid($reservationId);
        if ($stateVersion < 1 || $fence < 1 || ! in_array($expected, [ReservationState::Held, ReservationState::Dispatching], true)) {
            throw new InvalidArgumentException('A sweep needs the observed held or dispatching CAS coordinates.');
        }
        $direct = $this->store->outsideTransaction();
        $space = UsageStore::uuid($space);
        $identity = CommandIdentity::fromPayload(
            new Ref('tariffler', 'space', $space), new Ref('tariffler', 'system', 'reservation-sweeper'),
            self::SWEEP, "$id:$fence:".$expected->value, ['state_version' => (string) $stateVersion],
        );
        try {
            $result = $this->journal->run($identity, function (PostgresConnection $db) use ($identity, $space, $id, $stateVersion, $fence, $expected): CommandEffect {
                $this->quotas->policyEpoch($db, $space, lock: true);
                $this->store->lockReservationWindows($db, $space, $id);
                $row = $this->store->reservation($db, $space, $id, lock: true);
                if ($row === null) {
                    return UsageStore::reject('stale');
                }
                $decision = SweepReservations::classify(
                    $expected,
                    ReservationState::from($row->state),
                    $stateVersion,
                    $row->state_version,
                    $fence,
                    $row->fence,
                    $row->dispatch_attempt,
                    CommandJournal::now($db),
                    new DateTimeImmutable($row->lease_until),
                );
                if ($decision === 'stale') {
                    return UsageStore::reject('stale');
                }
                if ($decision === 'lease_not_due') {
                    throw new CatalogRejection('lease_not_due');
                }
                if (! $decision instanceof ReservationState) {
                    return UsageStore::reject('stale');
                }
                if ($decision === ReservationState::Expired) {
                    $this->store->returnHold($db, $row, $identity->source, 'reservation_expire');
                }
                $row = $this->store->cas($db, $row, $decision);

                return new CommandEffect(ref: $id, body: UsageStore::stateBody($row));
            });
        } catch (CatalogRejection $rejection) {
            // A not-yet-due scan can retry the same deterministic command when the deadline passes.
            return UsageStore::refused($direct, $identity, $rejection->getMessage());
        }

        return new ReservationReceipt($result);
    }

    private function transition(
        CommandIdentity $identity, AccessQuery $query, string $action, string $id, int $version, int $fence,
        ?string $attempt = null, ?DateTimeImmutable $leaseUntil = null, ?Ref $noEffect = null,
    ): ReservationReceipt {
        $prepared = $this->prepareDispatch($identity, $query, $action, $id, $version, $fence, $attempt, $leaseUntil, $noEffect);
        $receipt = $this->journal->standalone($identity, fn (PostgresConnection $db) => $this->executePreparedDispatch($db, $prepared)->command);

        return new ReservationReceipt($receipt, committedDispatch: $action === self::AUTHORIZE);
    }

    public function prepareDispatch(
        CommandIdentity $identity, AccessQuery $query, string $action, string $reservationId, int $stateVersion, int $fence,
        ?string $attempt = null, ?DateTimeImmutable $leaseUntil = null, ?Ref $noEffect = null,
    ): PreparedDispatchCommand {
        $this->store->outsideTransaction();
        $valid = match ($action) {
            self::AUTHORIZE => $attempt !== null && $leaseUntil === null && $noEffect === null,
            self::RENEW => $attempt === null && $leaseUntil !== null && $noEffect === null,
            self::RELEASE => $attempt === null && $leaseUntil === null && $noEffect === null,
            self::NO_EFFECT => $attempt !== null && $noEffect !== null && $leaseUntil === null,
            default => false,
        };
        if (! $valid) {
            throw new InvalidArgumentException('Invalid reservation transition or action-specific arguments.');
        }
        $id = UsageStore::uuid($reservationId);
        $attempt = Ref::normalizeId($attempt);
        [$proof, $previous] = $this->store->prepareAuthority($this->verifier, $identity, $query, $action,
            self::input($query, $id, $stateVersion, $fence, $attempt, $leaseUntil, $noEffect));

        return $this->issue(new PreparedDispatchCommand($identity, $query, $proof, $action, $id, $stateVersion, $fence,
            $attempt, $leaseUntil, $noEffect, $previous === null ? null : new ReservationReceipt($previous)));
    }

    public function executePreparedDispatch(PostgresConnection $db, PreparedDispatchCommand $prepared): ReservationReceipt
    {
        $this->requireIssued($prepared);
        $receipt = $this->store->runRevisionInTransaction($db, $prepared->identity, $prepared->query, $prepared->proof,
            $prepared->immediateReceipt?->command,
            fn (PostgresConnection $tx) => $this->transitionLocked($tx, $prepared->identity, $prepared->query, $prepared->proof,
                $prepared->action, $prepared->reservationId, $prepared->stateVersion, $prepared->fence,
                $prepared->attempt, $prepared->leaseUntil, $prepared->noEffect));

        return new ReservationReceipt($receipt);
    }

    private function transitionLocked(PostgresConnection $db, CommandIdentity $identity, AccessQuery $query, AuthorityProof $proof,
        string $action, string $id, int $version, int $fence, ?string $attempt, ?DateTimeImmutable $leaseUntil, ?Ref $noEffect): CommandEffect
    {
        $space = $identity->space->externalId;
        $decision = null;
        if ($action === self::AUTHORIZE || $action === self::RENEW) {
            $decision = $this->access->decideInTransaction($db, UsageStore::currentQuery($query), $proof, $action, $identity->operationKey);
            if ($decision->outcome !== DecisionOutcome::Allow) {
                return UsageStore::reject($decision->reason->value, $decision->outcome);
            }
        } else {
            $this->quotas->policyEpoch($db, $space, lock: true);
            if (($failure = $this->store->checkProof($db, $identity, $query, $proof, lock: true)) !== null) {
                return UsageStore::reject($failure->value);
            }
        }
        $windows = $this->store->lockReservationWindows($db, $space, $id);
        $row = $this->store->reservation($db, $space, $id, lock: true);
        if ($row === null || Ref::fromKey($row->source_ref)?->key() !== $identity->source->key()) {
            return UsageStore::reject('reservation_unavailable');
        }
        $snapshot = $this->store->snapshot($db, $row);
        if (! UsageStore::sameSubject($query, $snapshot)) {
            return UsageStore::reject('reservation_unavailable');
        }
        if ($row->fence !== $fence || $row->state_version !== $version) {
            return UsageStore::reject('stale');
        }
        $now = CommandJournal::now($db);
        $failure = $this->authority->check($db, $space, $decision === null ? $proof->evidences : $decision->verifiedEvidences, $action, $now);
        if ($failure !== null) {
            return UsageStore::reject($failure->value);
        }
        if ($decision === null) {
            return $this->releaseLocked($db, $row, $identity, $attempt, $noEffect, $now);
        }

        if ($row->state !== ReservationState::Held->value || $now >= new DateTimeImmutable($row->lease_until)) {
            return UsageStore::reject('stale');
        }
        foreach ($windows as $window) {
            if ($window->status !== 'open') {
                return UsageStore::reject('stream_window_sealed');
            }
        }
        if ($windows === [] || $now >= new DateTimeImmutable($snapshot->admitted_until)
            || CanonicalJson::encode($snapshot->coverage) !== CanonicalJson::encode(UsageStore::coverageKey($decision))) {
            return UsageStore::reject('stale_admission');
        }
        $binding = $this->funding->bindingAt($db, $space, $decision, $snapshot->meter->id, $now, coveragePath: $query->coveragePath)['binding'];
        if ($binding === null || $binding->id !== $snapshot->binding_id) {
            return UsageStore::reject('stale_admission');
        }
        if ($snapshot->billable_max !== '0') {
            $basis = $decision->overageFunding;
            $consent = $basis === null ? null : $this->funding->consentAt(
                $db, $space, $basis, $snapshot->meter->id, $now, $decision->policyEpoch, $decision->payerRef,
            );
            if ($consent === null || ! isset($snapshot->consent) || $consent->id !== $snapshot->consent->id
                || $consent->billing_route_version !== $snapshot->consent->billing_route_version) {
                return UsageStore::reject('stale_admission');
            }
        }

        if ($action === self::RENEW) {
            return $this->renewLocked($db, $row, $snapshot, $leaseUntil);
        }

        return $this->authorizeLocked($db, $row, $attempt, $now);
    }

    /**
     * @param  Reservation  $row
     * @param  Snapshot  $snapshot
     */
    private function renewLocked(
        PostgresConnection $db, stdClass $row, stdClass $snapshot, ?DateTimeImmutable $leaseUntil,
    ): CommandEffect {
        if ($row->dispatch_attempt !== null) {
            return UsageStore::reject('stale');
        }
        if ($leaseUntil === null || $leaseUntil <= new DateTimeImmutable($row->lease_until)
            || $leaseUntil > new DateTimeImmutable($snapshot->admitted_until)) {
            return UsageStore::reject('lease_outside_admission');
        }
        $row = $this->store->cas($db, $row, ReservationState::Held, ['lease_until' => CatalogStore::timestamp($leaseUntil)]);

        return new CommandEffect(ref: $row->id, body: UsageStore::stateBody($row));
    }

    /** @param Reservation $row */
    private function authorizeLocked(
        PostgresConnection $db, stdClass $row, ?string $attempt, DateTimeImmutable $now,
    ): CommandEffect {
        if ($row->dispatch_attempt !== null) {
            return UsageStore::reject('stale');
        }
        if ($attempt === null || trim($attempt) === '' || str_contains($attempt, "\0") || preg_match('//u', $attempt) !== 1) {
            throw new InvalidArgumentException('Authorizing dispatch requires a valid non-blank attempt key.');
        }
        $row = $this->store->cas($db, $row, ReservationState::Dispatching, [
            'dispatch_attempt' => $attempt, 'lease_until' => CatalogStore::timestamp($now->modify('+60 seconds')),
        ]);

        return new CommandEffect(ref: $row->id, body: UsageStore::stateBody($row));
    }

    /** @param Reservation $row */
    private function releaseLocked(
        PostgresConnection $db, stdClass $row, CommandIdentity $identity, ?string $attempt, ?Ref $noEffect, DateTimeImmutable $now,
    ): CommandEffect {
        $state = ReservationState::from($row->state);
        $allowed = $attempt === null
            ? $state === ReservationState::Held && $now < new DateTimeImmutable($row->lease_until)
            : in_array($state, [ReservationState::Dispatching, ReservationState::PendingReconciliation], true) && $row->dispatch_attempt === $attempt;
        if (! $allowed) {
            return UsageStore::reject('stale');
        }
        $this->store->returnHold($db, $row, $identity->source, 'reservation_release');
        $row = $this->store->cas($db, $row, ReservationState::Released);

        return new CommandEffect(ref: $row->id, body: UsageStore::stateBody($row) + ['no_effect_ref' => $noEffect]);
    }
}
