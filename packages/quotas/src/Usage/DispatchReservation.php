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
use Tariffler\Core\Data\CanonicalJson;
use Tariffler\Core\Data\CommandEffect;
use Tariffler\Core\Data\CommandIdentity;
use Tariffler\Core\Data\Ref;
use Tariffler\Core\Enums\DecisionOutcome;
use Tariffler\Core\Storage\CatalogStore;
use Tariffler\Core\Storage\CommandJournal;
use Tariffler\Quotas\Data\ReservationReceipt;
use Tariffler\Quotas\Enums\ReservationState;
use Tariffler\Quotas\Funding\ConfigureFunding;
use Tariffler\Quotas\Storage\QuotaStore;
use Tariffler\Quotas\Storage\UsageStore;

/**
 * @phpstan-import-type Reservation from UsageStore
 * @phpstan-import-type Snapshot from UsageStore
 */
final readonly class DispatchReservation
{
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
    ) {}

    /** @return array<string, mixed> */
    public static function input(
        AccessQuery $query, string $reservationId, int $stateVersion, int $fence,
        ?string $attempt = null, ?DateTimeImmutable $leaseUntil = null, ?Ref $noEffect = null,
    ): array {
        if ($stateVersion < 1 || $fence < 1 || $attempt === '') {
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
                if ($row === null || $row->fence !== $fence || $row->state_version !== $stateVersion || $row->state !== $expected->value) {
                    return UsageStore::reject('stale');
                }
                if (CommandJournal::now($db) < new DateTimeImmutable($row->lease_until)) {
                    throw new CatalogRejection('lease_not_due');
                }
                if ($expected === ReservationState::Held) {
                    $this->store->returnHold($db, $row, $identity->source, 'reservation_expire');
                }
                $next = $expected === ReservationState::Held ? ReservationState::Expired : ReservationState::PendingReconciliation;
                $row = $this->store->cas($db, $row, $next);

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
        $id = UsageStore::uuid($id);
        $attempt = Ref::normalizeId($attempt);
        UsageStore::matchIdentity($identity, $query, $action, self::input($query, $id, $version, $fence, $attempt, $leaseUntil, $noEffect));
        $direct = $this->store->outsideTransaction();
        $proof = $this->verifier->verify($query, $action, $identity->operationKey);
        if (($failure = $this->store->checkProof($direct, $identity, $query, $proof)) !== null) {
            return UsageStore::refused($direct, $identity, $failure);
        }

        $receipt = $this->journal->run($identity, function (PostgresConnection $db) use (
            $identity, $query, $proof, $action, $id, $version, $fence, $attempt, $leaseUntil, $noEffect,
        ): CommandEffect {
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
            if (! self::sameSubject($query, $snapshot)) {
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
            $binding = $this->funding->bindingAt($db, $space, $decision, $snapshot->meter->id, $now)['binding'];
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
                if ($leaseUntil === null || $leaseUntil <= new DateTimeImmutable($row->lease_until)
                    || $leaseUntil > new DateTimeImmutable($snapshot->admitted_until)) {
                    return UsageStore::reject('lease_outside_admission');
                }
                $row = $this->store->cas($db, $row, ReservationState::Held, ['lease_until' => CatalogStore::timestamp($leaseUntil)]);

                return new CommandEffect(ref: $id, body: UsageStore::stateBody($row));
            }
            $row = $this->store->cas($db, $row, ReservationState::Dispatching, [
                'dispatch_attempt' => $attempt, 'lease_until' => CatalogStore::timestamp($now->modify('+60 seconds')),
            ]);

            return new CommandEffect(ref: $id, body: UsageStore::stateBody($row));
        });

        return new ReservationReceipt($receipt, committedDispatch: $action === self::AUTHORIZE);
    }

    /** @param Snapshot $snapshot */
    private static function sameSubject(AccessQuery $query, stdClass $snapshot): bool
    {
        $original = $snapshot->query;

        return CanonicalJson::encode($query->beneficiary) === CanonicalJson::encode($original->beneficiary)
            && $query->serviceContext === $original->context && $query->featureKey === $original->feature
            && CanonicalJson::encode($query->seller) === CanonicalJson::encode($original->seller)
            && $query->environment === $original->environment;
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
