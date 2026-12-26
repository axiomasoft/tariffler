<?php

declare(strict_types=1);

namespace Tariffler\Quotas\Usage;

use DateTimeImmutable;
use Illuminate\Database\PostgresConnection;
use LogicException;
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
use Tariffler\Quotas\Data\PreparedReservation;
use Tariffler\Quotas\Data\PreparedReserveCommand;
use Tariffler\Quotas\Data\ReservationReceipt;
use Tariffler\Quotas\Enums\PoolMode;
use Tariffler\Quotas\Funding\ConfigureFunding;
use Tariffler\Quotas\Funding\MinorUnits;
use Tariffler\Quotas\Storage\IssuesPreparedCommands;
use Tariffler\Quotas\Storage\LockOrder;
use Tariffler\Quotas\Storage\QuotaStore;
use Tariffler\Quotas\Storage\UsageStore;
use WeakMap;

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
    use IssuesPreparedCommands;

    public const string ACTION = 'reserve_usage';

    public const int LEASE_SECONDS = 30;

    public const int ADMISSION_SECONDS = 300;

    /** @var WeakMap<object, ?string> */
    private WeakMap $expectedVersions;

    public function __construct(
        private CommandJournal $journal,
        private AuthorityVerifier $verifier,
        private AuthorityHeads $authority,
        private DecideAccess $access,
        private ConfigureFunding $funding,
        private QuotaStore $quotas,
        private UsageStore $store,
        private ?BillingRouteSupport $billing = null,
    ) {
        $this->issued = new WeakMap;
        $this->expectedVersions = new WeakMap;
    }

    /** @return array<string, mixed> */
    public static function input(AccessQuery $query, string $meter, string $maximum): array
    {
        return UsageStore::context($query) + ['meter_id' => UsageStore::uuid($meter), 'maximum' => MinorUnits::validate($maximum)];
    }

    public function reserve(
        CommandIdentity $identity,
        AccessQuery $query,
        string $meter,
        string $maximum,
        ?string $expectedBalanceVersion = null,
    ): ReservationReceipt {
        $prepared = $this->prepareReserve($identity, $query, $meter, $maximum, $expectedBalanceVersion);

        return new ReservationReceipt($this->journal->standalone($identity,
            fn (PostgresConnection $db) => $this->executePreparedReserve($db, $prepared)->command));
    }

    public function prepareReserve(
        CommandIdentity $identity,
        AccessQuery $query,
        string $meter,
        string $maximum,
        ?string $expectedBalanceVersion = null,
    ): PreparedReserveCommand {
        $prepared = $this->issue($this->store->prepareReserve(
            $this->verifier,
            $identity,
            $query,
            $meter,
            $maximum,
            fn (PostgresConnection $direct, CommandIdentity $id, AccessQuery $q, AuthorityProof $proof, string $meterId): array => $this->qualify($direct, $id, $q, $proof, $meterId),
        ));
        $this->expectedVersions[$prepared] = $expectedBalanceVersion;

        return $prepared;
    }

    public function executePreparedReserve(PostgresConnection $db, PreparedReserveCommand $prepared): ReservationReceipt
    {
        $this->requireIssued($prepared);
        $expectedBalanceVersion = $this->expectedVersions[$prepared] ?? null;

        return $this->store->executePreparedReserve($db, $prepared, function (PostgresConnection $tx, PreparedReservation $item) use ($expectedBalanceVersion): CommandEffect {
            $proof = $item->proof ?? throw new LogicException('Prepared reservation requires authority proof.');

            return $this->reserveLocked(
                $tx,
                $item->identity,
                $item->query,
                $proof,
                $item->meterId,
                $item->maximum,
                $item->consentId,
                $item->billingProof,
                $expectedBalanceVersion,
            );
        });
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
        ?string $expectedBalanceVersion = null,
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
        $binding = $this->funding->bindingAt($db, $space, $decision, $meter, $at, coveragePath: $query->coveragePath)['binding'];
        $includedBasis = $decision->includedFunding;
        if ($binding === null || $includedBasis === null) {
            return UsageStore::reject('missing_pool_binding', DecisionOutcome::Unresolved);
        }
        $meterRow = $this->meter($db, $space, $meter);
        if ($meterRow === null || $meterRow->aggregation !== 'additive') {
            return UsageStore::reject('meter_incompatible');
        }

        $applicableBindings = $this->funding->applicableBindings($db, $space, $decision, $meter, $at, $query->coveragePath, $binding);
        $consent = $this->consent($db, $space, $decision, $meter, $at);
        $paidBasis = $decision->overageFunding;
        $windows = $this->store->lockWindows($db, $space, $paidBasis === null ? [$includedBasis] : [$includedBasis, $paidBasis], $at);
        $rankedPools = $this->funding->rankedPools($db, $space, $binding);
        $poolIds = array_values($rankedPools);
        $balances = $this->quotas->lockPools($db, $space, [...$poolIds, ...array_column($applicableBindings, 'pool_id')]);
        $primaryBalance = $balances[$poolIds[0] ?? $binding->pool_id] ?? null;
        if ($primaryBalance === null || $primaryBalance->mode === PoolMode::Seats->value) {
            return UsageStore::reject('pool_unavailable');
        }
        $finitePoolIds = [];
        foreach ($poolIds as $poolId) {
            $bal = $balances[$poolId] ?? null;
            if ($bal !== null && $bal->mode === PoolMode::FiniteGrants->value) {
                $finitePoolIds[] = $poolId;
            }
        }
        $grantsByPool = $finitePoolIds === []
            ? []
            : $this->quotas->activeGrantsForPools($db, $space, $finitePoolIds, CommandJournal::now($db), lock: true);
        $bindingWindows = $this->funding->materializeBindingWindowsBatch($db, $space, $epoch, $applicableBindings, $at);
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
        $nowBinding = $this->funding->bindingAt($db, $space, $decision, $meter, $now, coveragePath: $query->coveragePath)['binding'];
        if ($nowBinding?->id !== $binding->id) {
            throw new CatalogRejection('stale_coverage');
        }
        $nowBindings = $this->funding->applicableBindings($db, $space, $decision, $meter, $now, $query->coveragePath, $nowBinding);
        if (array_column($nowBindings, 'id') !== array_column($applicableBindings, 'id')) {
            throw new CatalogRejection('stale_coverage');
        }

        $primaryWindowId = null;
        $ancestorBindingIds = [];
        foreach ($applicableBindings as $applicable) {
            if ($applicable->id !== $binding->id || $applicable->scope_mode === 'ancestor_hop') {
                $ancestorBindingIds[] = $applicable->id;
            }
        }
        $ancestorWindowIds = [];
        foreach ($bindingWindows as $winId => $win) {
            if (array_intersect($ancestorBindingIds, $win['binding_ids']) !== []) {
                $ancestorWindowIds[] = $winId;
            }
            if (in_array($binding->id, $win['binding_ids'], true)) {
                $primaryWindowId = $winId;
            }
        }
        $applicableWindowIds = LockOrder::sortIds(array_keys($bindingWindows));
        $consentSnapshot = $consent === null ? null : [
            'id' => $consent->id,
            'revision' => $consent->revision,
            'mode' => $consent->mode,
            'unit' => $consent->unit,
            'billing_route_version' => $consent->billing_route_version,
            'cap_id' => $cap['id'] ?? null,
            'cap_available' => $cap['available'] ?? null,
            'cap_limit' => $cap['limit'] ?? null,
        ];
        $billingProofSnapshot = $capability === null ? null : [
            'consent_id' => $consentId,
            'version' => $capability->version,
            'valid_until' => $capability->validUntil,
        ];
        $plan = ReservePlanner::plan(
            $meter,
            $meterRow->unit,
            $maximum,
            $now,
            $epoch,
            $decision->limitMinor,
            $binding->id,
            $binding->revision,
            $binding->pool_id,
            $rankedPools,
            $primaryWindowId,
            $applicableWindowIds,
            $ancestorWindowIds,
            $balances,
            $grantsByPool,
            $bindingWindows,
            $includedBasis->key(),
            $paidBasis?->key(),
            $consentSnapshot,
            $billingProofSnapshot,
            $expectedBalanceVersion,
        );
        if (! $plan['ok']) {
            throw new CatalogRejection($plan['reason'] ?? 'reserve_rejected');
        }
        $included = $plan['included_max'];
        $billable = $plan['billable_max'];
        if ($billable !== '0') {
            if ($consent === null || $cap === null) {
                throw new CatalogRejection('billing_route_unqualified');
            }
            if ($this->consent($db, $space, $decision, $meter, $now)?->id !== $consent->id) {
                throw new CatalogRejection('stale_consent');
            }
        }
        $paid = $billable !== '0' ? $paidBasis : null;
        $windows = UsageStore::workWindows($windows, $includedBasis, $paid);
        if ($windows === []) {
            throw new CatalogRejection('stream_window_unavailable');
        }
        $admittedUntil = $now->modify('+'.self::ADMISSION_SECONDS.' seconds');
        foreach ($windows as $window) {
            if ($window->status !== 'open' || $window->sealed_out_through !== null) {
                throw new CatalogRejection('stream_window_sealed');
            }
            if ($now < new DateTimeImmutable($window->starts_at)) {
                throw new CatalogRejection('stream_window_not_open');
            }
            $admittedUntil = min($admittedUntil, new DateTimeImmutable($window->ends_at));
        }
        foreach ($applicableBindings as $subBinding) {
            if ($subBinding->sublimit_minor !== null) {
                $calendar = QuotaStore::calendar($subBinding->sublimit_calendar_ref, $subBinding->sublimit_calendar_version, $subBinding->sublimit_calendar_rules);
                $admittedUntil = min($admittedUntil, $calendar->period($at)['end']);
            }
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
        /** @var list<Part> $parts */
        $parts = array_map(
            static function (array $planned): array {
                unset($planned['ordinal']);

                return $planned;
            },
            $plan['parts'],
        );
        $snapshot = $this->snapshot($query, $decision, $binding, $meterRow, $parts, $windows, $included, $billable, $admittedUntil, $applicableWindowIds, $plan['balance_version']);
        if ($billable !== '0') {
            $snapshot['consent'] = UsageStore::consentSnapshot($consent);
            $snapshot['consent_window_limit'] = $cap['limit'];
            $snapshot['commercial_window_id'] = $originalWindow->id;
            $snapshot['commercial_mapping'] = UsageStore::commercialMapping($consent, $originalWindow, $capability->commercialMapping, $query->beneficiary);
            $snapshot['billing_route_valid_until'] = CatalogStore::timestamp($capability->validUntil);
        }

        return $this->store->hold($db, $identity, $at, $epoch, $originalBasis, $originalWindow->period_ref,
            $windows, $snapshot, $parts, $lease, $included, $billable, $applicableWindowIds);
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
     * @param  Binding  $binding
     * @param  Meter  $meter
     * @param  list<Part>  $parts
     * @param  list<Window>  $windows
     * @param  list<string>  $bindingWindowIds
     * @return array<string, mixed>
     */
    private function snapshot(
        AccessQuery $query, CoverageDecision $decision, stdClass $binding, stdClass $meter, array $parts,
        array $windows, string $included, string $billable, DateTimeImmutable $admittedUntil, array $bindingWindowIds = [],
        ?string $balanceVersion = null,
    ): array {
        return [
            'query' => UsageStore::context($query),
            'coverage' => UsageStore::coverageKey($decision),
            'coverage_path' => array_map(static fn ($hop): array => (array) $hop, $decision->coveragePath),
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
        ] + ($bindingWindowIds === [] ? [] : ['binding_windows' => $bindingWindowIds])
          + ($balanceVersion === null ? [] : ['balance_version' => $balanceVersion]);
    }
}
