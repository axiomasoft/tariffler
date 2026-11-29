<?php

declare(strict_types=1);

namespace Tariffler\Quotas\Usage;

use DateTimeImmutable;
use Illuminate\Database\PostgresConnection;
use stdClass;
use Tariffler\Core\Access\AuthorityHeads;
use Tariffler\Core\Access\DecideAccess;
use Tariffler\Core\Catalog\CatalogRejection;
use Tariffler\Core\Contracts\AuthorityVerifier;
use Tariffler\Core\Data\AccessQuery;
use Tariffler\Core\Data\AuthorityProof;
use Tariffler\Core\Data\CommandEffect;
use Tariffler\Core\Data\CommandIdentity;
use Tariffler\Core\Data\CoverageDecision;
use Tariffler\Core\Data\Ref;
use Tariffler\Core\Enums\DecisionOutcome;
use Tariffler\Core\Storage\CatalogStore;
use Tariffler\Core\Storage\CommandJournal;
use Tariffler\Quotas\Contracts\BillingRouteSupport;
use Tariffler\Quotas\Data\BillingRouteProof;
use Tariffler\Quotas\Data\ReservationReceipt;
use Tariffler\Quotas\Enums\PoolMode;
use Tariffler\Quotas\Funding\ConfigureFunding;
use Tariffler\Quotas\Funding\MinorUnits;
use Tariffler\Quotas\Storage\QuotaStore;
use Tariffler\Quotas\Storage\UsageStore;

/**
 * @phpstan-import-type Part from UsageStore
 * @phpstan-import-type Window from UsageStore
 * @phpstan-import-type Binding from QuotaStore
 * @phpstan-import-type Consent from QuotaStore
 * @phpstan-import-type Grant from QuotaStore
 *
 * @phpstan-type Meter stdClass&object{id: string, unit: string, aggregation: string}
 */
final readonly class ReserveUsage
{
    public const string ACTION = 'reserve_usage';

    public const int LEASE_SECONDS = 30;

    public const int ADMISSION_SECONDS = 300;

    public function __construct(
        private CommandJournal $journal,
        private AuthorityVerifier $verifier,
        private AuthorityHeads $authority,
        private DecideAccess $access,
        private ConfigureFunding $funding,
        private QuotaStore $quotas,
        private UsageStore $store,
        private ?BillingRouteSupport $billing = null,
    ) {}

    /** @return array<string, mixed> */
    public static function input(AccessQuery $query, string $meter, string $maximum): array
    {
        return UsageStore::context($query) + ['meter_id' => UsageStore::uuid($meter), 'maximum' => MinorUnits::validate($maximum)];
    }

    public function reserve(CommandIdentity $identity, AccessQuery $query, string $meter, string $maximum): ReservationReceipt
    {
        $meter = UsageStore::uuid($meter);
        $maximum = MinorUnits::validate($maximum);
        UsageStore::matchIdentity($identity, $query, self::ACTION, self::input($query, $meter, $maximum));
        $direct = $this->store->outsideTransaction();
        $proof = $this->verifier->verify($query, self::ACTION, $identity->operationKey);
        if (($failure = $this->store->checkProof($direct, $identity, $query, $proof)) !== null) {
            return UsageStore::refused($direct, $identity, $failure);
        }
        if (($previous = $this->journal->lookup($identity)) !== null) {
            return new ReservationReceipt($previous);
        }

        [$consentId, $capability] = $maximum === '0' ? [null, null] : $this->qualify($direct, $identity, $query, $proof, $meter);
        $receipt = $this->journal->run($identity, function (PostgresConnection $db) use (
            $identity, $query, $proof, $meter, $maximum, $consentId, $capability,
        ): CommandEffect {
            try {
                // A rejection rolls back any newly materialized budget windows while retaining the command outcome.
                return $db->transaction(fn (): CommandEffect => $this->reserveLocked($db, $identity, $query, $proof, $meter, $maximum, $consentId, $capability));
            } catch (CatalogRejection $rejection) {
                return UsageStore::reject($rejection->getMessage());
            }
        });

        return new ReservationReceipt($receipt);
    }

    /** @return array{?string, ?BillingRouteProof} */
    private function qualify(PostgresConnection $db, CommandIdentity $identity, AccessQuery $query, AuthorityProof $proof, string $meter): array
    {
        if ($this->billing === null) {
            return [null, null];
        }
        $space = $identity->space->externalId;
        $at = $query->effectiveAt ?? CommandJournal::now($db);
        [$decision, $meterRow, $consent] = $this->quotas->snapshot(function (PostgresConnection $db) use ($identity, $query, $proof, $space, $meter, $at): array {
            $decision = $this->access->onSnapshot($db, $query, $proof, self::ACTION, required: true, operationKey: $identity->operationKey);

            return [$decision, $this->meter($db, $space, $meter), $this->consent($db, $space, $decision, $meter, $at)];
        });
        if ($decision->overageFunding === null || $meterRow === null || $consent === null || $consent->mode !== 'postpaid') {
            return [null, null];
        }
        $price = Ref::fromKey($consent->price_ref);

        return [$consent->id, $price === null ? null : $this->billing->qualify($decision->overageFunding, $meter, $meterRow->unit, $price)];
    }

    /** @param numeric-string $maximum */
    private function reserveLocked(
        PostgresConnection $db, CommandIdentity $identity, AccessQuery $query, AuthorityProof $proof,
        string $meter, string $maximum, ?string $consentId, ?BillingRouteProof $capability,
    ): CommandEffect {
        $space = $identity->space->externalId;
        $at = $query->effectiveAt ?? CommandJournal::now($db);
        $decision = $this->access->decideInTransaction($db, UsageStore::currentQuery($query), $proof, self::ACTION, $identity->operationKey);
        if ($decision->outcome !== DecisionOutcome::Allow) {
            return UsageStore::reject($decision->reason->value, $decision->outcome);
        }
        if ($query->effectiveAt !== null) {
            $service = $this->access->onSnapshot($db, $query, $proof, self::ACTION, required: true, operationKey: $identity->operationKey);
            if (! UsageStore::sameCoverage($decision, $service)) {
                return UsageStore::reject('stale_coverage');
            }
        }
        $epoch = (int) $decision->policyEpoch;
        $binding = $this->funding->bindingAt($db, $space, $decision, $meter, $at)['binding'];
        $includedBasis = $decision->includedFunding;
        if ($binding === null || $includedBasis === null) {
            return UsageStore::reject('missing_pool_binding', DecisionOutcome::Unresolved);
        }
        $meterRow = $this->meter($db, $space, $meter);
        if ($meterRow === null || $meterRow->aggregation !== 'additive') {
            return UsageStore::reject('meter_incompatible');
        }

        $consent = $this->consent($db, $space, $decision, $meter, $at);
        $paidBasis = $decision->overageFunding;
        $windows = $this->store->lockWindows($db, $space, $paidBasis === null ? [$includedBasis] : [$includedBasis, $paidBasis], $at);
        $balance = $this->quotas->lockPools($db, $space, [$binding->pool_id])[$binding->pool_id] ?? null;
        if ($balance === null || $balance->mode === PoolMode::Seats->value) {
            return UsageStore::reject('pool_unavailable');
        }
        $limit = $binding->sublimit_minor === null ? null : array_values(
            $this->funding->materializeBindingWindows($db, $space, $epoch, $binding->id, [$at]),
        )[0];
        $grants = $balance->mode === PoolMode::FiniteGrants->value
            ? $this->quotas->activeGrants($db, $space, $binding->pool_id, CommandJournal::now($db), lock: true)
            : [];
        $cap = null;
        if ($consent !== null && $capability !== null && $consent->id === $consentId && $consent->billing_route_version === $capability->version
            && $consent->unit === $meterRow->unit && $consent->mode === 'postpaid' && $capability->validUntil > CommandJournal::now($db)) {
            $cap = array_values($this->funding->materializeConsentWindows($db, $space, $epoch, $consent->id, [$at]))[0];
        }

        $now = CommandJournal::now($db);
        $failure = $this->authority->check($db, $space, $decision->verifiedEvidences, self::ACTION, $now);
        if ($failure !== null) {
            throw new CatalogRejection($failure->value);
        }
        if ($this->funding->bindingAt($db, $space, $decision, $meter, $now)['binding']?->id !== $binding->id) {
            throw new CatalogRejection('stale_coverage');
        }
        $target = MinorUnits::min($maximum, MinorUnits::validate($decision->limitMinor ?? $maximum));
        if ($limit !== null) {
            $target = MinorUnits::min($target, MinorUnits::validate($limit['available']));
        }
        $parts = $this->includedParts($meter, $binding->pool_id, $limit['id'] ?? null, $target, $balance->mode, $grants, $now);
        $included = '0';
        foreach ($parts as $part) {
            $included = bcadd($included, $part['included_max'], 0);
        }
        if ($balance->mode === PoolMode::Unlimited->value && strlen(bcadd($balance->held, $included, 0)) > 38) {
            throw new CatalogRejection('quantity_overflow');
        }
        $billable = bcsub($maximum, $included, 0);
        if ($billable !== '0') {
            if ($consent === null) {
                throw new CatalogRejection('overage_not_permitted');
            }
            if ($cap === null || $capability === null || $capability->validUntil <= $now) {
                throw new CatalogRejection('billing_route_unqualified');
            }
            if ($this->consent($db, $space, $decision, $meter, $now)?->id !== $consent->id) {
                throw new CatalogRejection('stale_consent');
            }
            if (bccomp($billable, MinorUnits::validate($cap['available']), 0) > 0) {
                throw new CatalogRejection('consent_cap_exceeded');
            }
            $parts[] = self::part($meter, null, null, null, $cap['id'], '0', $billable);
        }
        $paid = $billable !== '0' ? $paidBasis : null;
        $windows = UsageStore::workWindows($windows, $includedBasis, $paid);
        if ($windows === []) {
            throw new CatalogRejection('stream_window_unavailable');
        }
        $admittedUntil = $now->modify('+'.self::ADMISSION_SECONDS.' seconds');
        foreach ($windows as $window) {
            if ($window->status !== 'open') {
                throw new CatalogRejection('stream_window_sealed');
            }
            if ($now < new DateTimeImmutable($window->starts_at)) {
                throw new CatalogRejection('stream_window_not_open');
            }
            $admittedUntil = min($admittedUntil, new DateTimeImmutable($window->ends_at));
        }
        if ($limit !== null) {
            $calendar = QuotaStore::calendar($binding->sublimit_calendar_ref, $binding->sublimit_calendar_version, $binding->sublimit_calendar_rules);
            $admittedUntil = min($admittedUntil, $calendar->period($at)['end']);
        }
        if ($billable !== '0') {
            $calendar = QuotaStore::calendar($consent->calendar_ref, $consent->calendar_version, $consent->calendar_rules);
            $admittedUntil = min($admittedUntil, $capability->validUntil, $calendar->period($at)['end']);
        }
        if ($now >= $admittedUntil) {
            throw new CatalogRejection('admission_expired');
        }

        $lease = min($admittedUntil, $now->modify('+'.self::LEASE_SECONDS.' seconds'));
        $originalBasis = $paid ?? $includedBasis;
        $originalWindow = UsageStore::workWindows($windows, $originalBasis, null)[0];
        $snapshot = $this->snapshot($query, $decision, $binding, $meterRow, $parts, $windows, $included, $billable, $admittedUntil);
        if ($billable !== '0') {
            $consentSnapshot = UsageStore::consentSnapshot($consent);
            $snapshot['consent'] = $consentSnapshot;
            $snapshot['commercial_mapping'] = (object) ([
                'agreementRef' => $consentSnapshot['agreement_ref'], 'agreementRevision' => $consent->agreement_revision,
                'componentRef' => $consentSnapshot['component_ref'], 'priceRef' => $consentSnapshot['price_ref'],
                'periodRef' => $originalWindow->period_ref, 'periodStart' => $originalWindow->starts_at,
                'periodEnd' => $originalWindow->ends_at, 'routeVersion' => $capability->version, 'consentValid' => $consent->valid,
            ] + $capability->commercialMapping + ['subjectRef' => $query->beneficiary]);
            $snapshot['billing_route_valid_until'] = CatalogStore::timestamp($capability->validUntil);
        }

        return $this->store->hold($db, $identity, $at, $epoch, $originalBasis, $originalWindow->period_ref,
            $windows, $snapshot, $parts, $lease, $included, $billable);
    }

    /** @return Meter|null */
    private function meter(PostgresConnection $db, string $space, string $meter): ?stdClass
    {
        /** @var Meter|null */
        return $this->quotas->query($db, 'trf_meters', $space)->where('id', $meter)->first();
    }

    /** @return Consent|null */
    private function consent(PostgresConnection $db, string $space, CoverageDecision $decision, string $meter, DateTimeImmutable $at): ?stdClass
    {
        return $decision->outcome === DecisionOutcome::Allow && $decision->overageFunding !== null && $decision->payerRef !== null
            ? $this->funding->consentAt($db, $space, $decision->overageFunding, $meter, $at, $decision->policyEpoch, $decision->payerRef)
            : null;
    }

    /**
     * @param  list<Grant>  $grants
     * @param  numeric-string  $target
     * @return list<Part>
     */
    private function includedParts(
        string $meter, string $pool, ?string $window, string $target, string $mode, array $grants, DateTimeImmutable $now,
    ): array {
        if ($mode === PoolMode::Unlimited->value) {
            return $target === '0' ? [] : [self::part($meter, $pool, null, $window, null, $target, '0')];
        }
        $parts = [];
        foreach ($grants as $grant) {
            if ($target === '0') {
                break;
            }
            if (($grant->expires_at !== null && new DateTimeImmutable($grant->expires_at) <= $now)
                || ($grant->voided_at !== null && new DateTimeImmutable($grant->voided_at) <= $now)) {
                continue;
            }
            $take = MinorUnits::min($target, QuotaStore::free($grant));
            if ($take !== '0') {
                $parts[] = self::part($meter, $pool, $grant->id, $window, null, $take, '0');
                $target = bcsub($target, $take, 0);
            }
        }

        return $parts;
    }

    /**
     * @param  numeric-string  $included
     * @param  numeric-string  $billable
     * @return Part
     */
    private static function part(
        string $meter, ?string $pool, ?string $grant, ?string $binding, ?string $consent, string $included, string $billable,
    ): array {
        return [
            'meter_id' => $meter, 'pool_id' => $pool, 'grant_id' => $grant,
            'binding_window_id' => $binding, 'consent_window_id' => $consent, 'included_max' => $included, 'billable_max' => $billable,
        ];
    }

    /**
     * @param  Binding  $binding
     * @param  Meter  $meter
     * @param  list<Part>  $parts
     * @param  list<Window>  $windows
     * @return array<string, mixed>
     */
    private function snapshot(
        AccessQuery $query, CoverageDecision $decision, stdClass $binding, stdClass $meter, array $parts,
        array $windows, string $included, string $billable, DateTimeImmutable $admittedUntil,
    ): array {
        return [
            'query' => UsageStore::context($query),
            'coverage' => UsageStore::coverageKey($decision),
            'policy' => $decision->metadata, 'limit_minor' => $decision->limitMinor,
            'authority_proofs' => array_map(static fn ($proof): array => [
                'authority_ref' => $proof->authorityRef, 'stream_scope_ref' => $proof->streamScopeRef,
                'subject_scope_ref' => $proof->subjectScopeRef, 'expected_epoch' => (string) $proof->expectedEpoch,
                'minimum_source_seq' => (string) $proof->minimumSourceSeq, 'checked_at' => CatalogStore::timestamp($proof->checkedAt),
                'valid_until' => CatalogStore::timestamp($proof->validUntil), 'scope' => $proof->scope,
                'outcome' => $proof->outcome->value, 'digest' => $proof->digest,
            ], $decision->verifiedEvidences),
            'binding_id' => $binding->id, 'binding_revision' => $binding->revision, 'pool_id' => $binding->pool_id,
            'meter' => array_intersect_key((array) $meter, array_flip(['id', 'meter_key', 'version', 'unit', 'scale', 'aggregation', 'handler_id', 'handler_version', 'digest'])),
            'allocator_version' => '1', 'included_max' => $included, 'billable_max' => $billable, 'parts' => $parts,
            'windows' => array_map(static fn (stdClass $window): array => array_diff_key((array) $window, ['basis_refs' => true]), $windows),
            'admitted_until' => CatalogStore::timestamp($admittedUntil),
        ];
    }
}
