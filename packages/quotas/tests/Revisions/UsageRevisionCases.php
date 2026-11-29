<?php

declare(strict_types=1);

namespace Tariffler\Quotas\Tests\Revisions;

use DateTimeImmutable;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\TestWith;
use Tariffler\Core\Access\DecideAccess;
use Tariffler\Core\Catalog\AssignPlan;
use Tariffler\Core\Enums\CommandResultCode;
use Tariffler\Core\Enums\FundingMode;
use Tariffler\Core\Storage\CommandJournal;
use Tariffler\Quotas\Data\AllocationResult;
use Tariffler\Quotas\Data\PreapprovedBasis;
use Tariffler\Quotas\Data\ReservationReceipt;
use Tariffler\Quotas\Data\ResolutionEvidence;
use Tariffler\Quotas\Data\ResolutionReceipt;
use Tariffler\Quotas\Data\UsageFact;
use Tariffler\Quotas\Enums\ReservationState;
use Tariffler\Quotas\Enums\ResolutionDisposition;
use Tariffler\Quotas\Funding\ConfigureFunding;
use Tariffler\Quotas\Funding\GrantLedger;
use Tariffler\Quotas\Storage\UsageRevisions;
use Tariffler\Quotas\Storage\UsageStore;
use Tariffler\Quotas\Storage\VerifyProjections;
use Tariffler\Quotas\Tests\Concurrency\ReservationHarness as Fixture;
use Tariffler\Quotas\Usage\CorrectUsage;
use Tariffler\Quotas\Usage\DispatchReservation;
use Tariffler\Quotas\Usage\ReadUsage;
use Tariffler\Quotas\Usage\ReserveUsage;
use Tariffler\Quotas\Usage\ResolveAllocation;
use Tariffler\Quotas\Usage\SettleUsage;
use Throwable;

trait UsageRevisionCases
{
    #[TestWith(['450', '200', '250', '0', '250'])]
    #[TestWith(['150', '150', '0', '0', '0'])]
    #[TestWith(['540', '200', '300', '40', null])]
    public function test_usage_replaces_the_full_split_on_the_original_funding(
        string $quantity, string $included, string $billable, string $unresolved, ?string $export,
    ): void {
        $this->seedFunding('300', '1000');
        $a = $this->revisionReserve('A', 'work-A', '800');
        $b = $this->revisionReserve('B', 'work-B', '500', ['200', '300']);
        $at = CommandJournal::now($this->db);
        $factA = $this->revisionFact($at, 'fact-A', '800', 'work-A', $a);
        $factB = $this->revisionFact($at, 'fact-B', '500', 'work-B', $b);
        $this->assertSplit(['800', '0', '0'], $this->revisionSettle('A', $a, $factA, 'settle-A'));
        $original = $this->revisionSettle('B', $b, $factB, 'settle-B');
        $this->assertSplit(['200', '300', '0'], $original);
        self::assertSame('300', $original->export_quantity);
        self::assertSame('M1', $original->payer?->externalId);
        self::assertSame('settled', $this->db->table('trf_reservations')->where('id', $b->reservationId)->value('state'));
        self::assertSame('0', $this->db->table('trf_pool_balances')->sole()->held);
        self::assertSame('0', $this->db->table('trf_consent_windows')->sole()->held);
        $replayed = $this->revisionSettle('B', $b, $factB, 'settle-B');
        self::assertTrue($replayed->replayed);
        self::assertSame($original->revisionId, $replayed->revisionId);

        $this->revisionChangePayer($at->modify('-1 second'));
        $this->db->table('trf_stream_windows')->update(['status' => 'sealed']);
        $fact = $this->revisionFact($at, 'fact-B', $quantity, 'work-B', $b, 2, $original->digest);
        $result = $this->revisionCorrect('B', $fact, 'correct-B');
        $this->assertSplit([$included, $billable, $unresolved], $result);
        self::assertSame($export, $result->export_quantity);
        self::assertSame($export === null ? 0 : 1, $result->new_billable_lines);
        self::assertSame(bcsub($billable, '300', 0), $result->billable_delta);
        self::assertSame('M1', $result->payer?->externalId);
        self::assertSame('fact-B', $result->factId);
        self::assertSame($b->snapshotId, $result->snapshotId);
        self::assertSame('period', $result->periodRef);
        self::assertSame('M1', $result->originalBasis?->externalId);
        self::assertSame('token-v1', $result->commercialMapping['priceRef']['external_id']);
        self::assertSame('M1', $result->commercialMapping['billingAccountRef']['external_id']);
        self::assertSame('open', $this->db->table('trf_stream_windows')->where('period_ref', 'period')->value('status'));
        $replayed = $this->revisionCorrect('B', $fact, 'correct-B-new-key');
        self::assertTrue($replayed->replayed);
        self::assertSame($result->revisionId, $replayed->revisionId);
        self::assertSame(3, $this->db->table('trf_usage_revisions')->count());
        self::assertSame($quantity, $this->db->table('trf_usage_allocations')->where('usage_revision_id', $result->revisionId)->sum('quantity'));
        self::assertSame(bcadd('800', $included, 0), $this->db->table('trf_grants')->sole()->used);
        self::assertSame($included, $this->db->table('trf_binding_windows')->where('sublimit_key', 'B')->value('used'));
        self::assertSame($billable, $this->revisionCapUsed('M1'));
        self::assertSame('0', $this->revisionCapUsed('M2'));

        $moves = $this->db->table('trf_movements')->where('usage_revision_id', $result->revisionId);
        self::assertSame(bcsub($included, '200', 0), (string) (clone $moves)->sum('delta_used'));
        self::assertSame(bcsub($billable, '300', 0), (string) (clone $moves)->sum('cap_used_delta'));
        if ($unresolved !== '0') {
            $this->assertResolutionHistory($at, $b, $result);
        }
        self::assertSame([], $this->app->make(VerifyProjections::class)->verify(Fixture::SPACE));
    }

    public function test_usage_released_units_spent_by_another_school_stay_unresolved(): void
    {
        $this->seedFunding('300', '200');
        $a = $this->revisionReserve('A', 'work-A', '500');
        $at = CommandJournal::now($this->db);
        $original = $this->revisionSettle('A', $a, $this->revisionFact($at, 'fact-A', '100', 'work-A', $a), 'settle-A');
        $this->assertSplit(['100', '0', '0'], $original);
        self::assertSame('0', $this->db->table('trf_consent_windows')->sole()->held);
        $b = $this->revisionReserve('B', 'work-B', '100');
        $this->assertSplit(['100', '0', '0'], $this->revisionSettle('B', $b, $this->revisionFact($at, 'fact-B', '100', 'work-B', $b), 'settle-B'));
        $grant = ['new-lot', Fixture::ref('owner', 'A'), '1', '100', $at, null, Fixture::ref('evidence', 'new-lot')];
        self::assertSame(CommandResultCode::Succeeded, $this->app->make(GrantLedger::class)->issueGrant(
            $this->proof(GrantLedger::ISSUE_GRANT, $this->poolA, 'new-lot', GrantLedger::issueInput(...$grant)), ...$grant,
        )->resultCode);

        $fact = $this->revisionFact($at, 'fact-A', '150', 'work-A', $a, 2, $original->digest);
        $result = $this->revisionCorrect('A', $fact, 'correct-A');
        $this->assertSplit(['100', '0', '50'], $result);
        self::assertSame('original_capacity_unavailable', $result->reason);
        self::assertNull($result->export_quantity);
        self::assertSame(0, $result->new_billable_lines);
        self::assertSame('200', $this->db->table('trf_pool_balances')->sole()->used);
        self::assertSame([], $this->app->make(VerifyProjections::class)->verify(Fixture::SPACE));
    }

    public function test_usage_returns_a_late_reduction_to_the_closed_original_lot(): void
    {
        $this->seedFunding('300', '200');
        $a = $this->revisionReserve('A', 'work-A', '500');
        $at = CommandJournal::now($this->db);
        $original = $this->revisionSettle('A', $a, $this->revisionFact($at, 'fact-A', '500', 'work-A', $a), 'settle-A');
        $grant = $this->db->table('trf_grants')->sole();
        $void = [$this->poolA, $at, 'closed', Fixture::ref('evidence', 'void')];
        $receipt = $this->app->make(GrantLedger::class)->voidGrant(
            $this->proof(GrantLedger::VOID_GRANT, $grant->id, 'void-grant', GrantLedger::voidInput(...$void)), ...$void,
        );
        self::assertSame(CommandResultCode::Succeeded, $receipt->resultCode);
        $result = $this->revisionCorrect('A', $this->revisionFact($at, 'fact-A', '150', 'work-A', $a, 2, $original->digest), 'correct-A');
        $this->assertSplit(['150', '0', '0'], $result);
        self::assertSame('0', $result->export_quantity);
        $movement = $this->db->table('trf_movements')->where('usage_revision_id', $result->revisionId)->whereNotNull('grant_id')->sole();
        self::assertSame([$grant->id, '-50', '50'], [$movement->grant_id, $movement->delta_used, $movement->delta_expired]);
        $higher = $this->revisionCorrect('A', $this->revisionFact($at, 'fact-A', '200', 'work-A', $a, 3, $result->digest), 'correct-again');
        $this->assertSplit(['150', '0', '50'], $higher);
        self::assertSame([], $this->app->make(VerifyProjections::class)->verify(Fixture::SPACE));
    }

    public function test_usage_requires_final_work_and_retries_a_missing_predecessor(): void
    {
        $this->seedFunding('300', '200');
        $a = $this->revisionReserve('A', 'work-A', '500');
        $at = CommandJournal::now($this->db);
        $nonfinal = $this->revisionFact($at, 'fact-A', '500', 'work-A', $a, final: false);
        $wrong = $this->revisionFact($at, 'fact-A', '500', 'wrong-work', $a);
        self::assertSame('fact_not_final', $this->revisionSettle('A', $a, $nonfinal, 'settle-A')->reason);
        self::assertSame('conflict', $this->revisionSettle('A', $a, $wrong, 'wrong-work')->reason);
        self::assertSame('200', $this->db->table('trf_pool_balances')->sole()->held);
        $this->forceDeadline($a->reservationId);
        $swept = $this->app->make(DispatchReservation::class)->escalateExpiredDispatch(
            Fixture::SPACE, $a->reservationId, $a->stateVersion, $a->fence, ReservationState::Dispatching,
        );
        self::assertSame(ReservationState::PendingReconciliation, $swept->state);
        $original = $this->revisionSettle('A', $a, $this->revisionFact($at, 'fact-A', '500', 'work-A', $a), 'settle-A');
        $this->assertSplit(['200', '300', '0'], $original);
        $fact2 = $this->revisionFact($at, 'fact-A', '450', 'work-A', $a, 2, $original->digest);
        $snapshot = $this->app->make(UsageStore::class)->snapshotById($this->db, Fixture::SPACE, $a->snapshotId);
        $digest2 = UsageRevisions::digest($fact2, $snapshot, Fixture::ref('reason', 'supplier-replacement'));
        $fact3 = $this->revisionFact($at, 'fact-A', '460', 'work-A', $a, 3, $digest2);
        self::assertSame('predecessor_expected', $this->revisionCorrect('A', $fact3, 'third')->reason);
        $badDigest = $this->revisionFact($at, 'fact-A', '450', 'work-A', $a, 2, str_repeat('f', 64));
        self::assertSame('conflict', $this->revisionCorrect('A', $badDigest, 'bad-digest')->reason);
        $this->db->enableQueryLog();
        $result2 = $this->revisionCorrect('A', $fact2, 'second');
        $queries = array_column($this->db->getQueryLog(), 'query');
        $this->db->disableQueryLog();
        $locks = array_values(array_filter($queries, static fn (string $sql): bool => str_contains($sql, 'pg_advisory_xact_lock')
            || str_contains($sql, 'for share') || str_contains($sql, 'for no key update')));
        self::assertStringContainsString('pg_advisory_xact_lock', $locks[0]);
        $this->assertOrder($locks, ['trf_spaces', 'trf_authority_heads', 'trf_stream_windows', 'trf_pool_balances',
            'trf_binding_windows', 'trf_grants', 'trf_consent_windows']);
        self::assertSame($digest2, $result2->digest);
        $this->assertSplit(['200', '260', '0'], $this->revisionCorrect('A', $fact3, 'third'));
        self::assertSame($result2->revisionId, $this->revisionCorrect('A', $fact2, 'second-again')->revisionId);
        self::assertSame('conflict', $this->revisionCorrect('A', $badDigest, 'different-replacement')->reason);
    }

    #[TestWith(['postpaid'])]
    #[TestWith(['storage-gauge/import-17'])]
    public function test_usage_records_explicit_postpaid_and_rejects_hard_limit_bypass(string $factId): void
    {
        $this->seedFunding('300', '1000');
        $at = CommandJournal::now($this->db);
        $fact = $this->revisionFact($at, $factId, '350');
        $consent = $this->db->table('trf_consents')->sole()->id;
        $query = Fixture::query('A');
        $service = $this->app->make(SettleUsage::class);
        $record = function (PreapprovedBasis $basis, string $key) use ($fact, $query, $service): AllocationResult {
            $identity = $this->fixture->identity($query, SettleUsage::RECORD, $key, SettleUsage::recordInput($query, $basis, $fact));

            return $service->record($identity, $query, $basis, $fact);
        };
        self::assertSame('reservation_required', $record(new PreapprovedBasis($consent, '350', true, true), 'hard')->reason);
        self::assertSame('reservation_required', $record(new PreapprovedBasis($consent, '350', false, false), 'no-approval')->reason);
        self::assertSame(0, $this->db->table('trf_usage_revisions')->count());
        $basis = new PreapprovedBasis($consent, '350', true, false);
        $result = $record($basis, 'record');
        $this->assertSplit(['0', '300', '50'], $result);
        self::assertSame('M1', $result->payer?->externalId);
        self::assertSame($result->revisionId, $record($basis, 'record')->revisionId);
        self::assertTrue($record($basis, 'record-replayed')->replayed);
        $replacement = $this->revisionFact($at, $factId, '100', revision: 2, predecessor: $result->digest);
        $this->assertSplit(['0', '100', '0'], $this->revisionCorrect('A', $replacement, 'correct-record'));
        self::assertSame(0, $this->db->table('trf_reservations')->count());
        self::assertSame('0', $this->db->table('trf_pool_balances')->sole()->used);
        self::assertSame([], $this->app->make(VerifyProjections::class)->verify(Fixture::SPACE));
    }

    public function test_usage_records_an_original_consent_without_widening_the_shared_cap(): void
    {
        $this->seedFunding('300', '1000');
        $original = $this->db->table('trf_consents')->sole();
        $epoch = $this->db->table('trf_spaces')->sole()->policy_epoch;
        $payer = Fixture::ref('payer', 'M1');
        $args = ['bucket', Fixture::ref('basis', 'M1'), $payer, $payer, Fixture::ref('agreement', 'M1'), '2',
            Fixture::ref('component', 'overage'), $this->meter, 'token', '120', $this->calendar, 'postpaid',
            Fixture::ref('evidence', 'new-cap'), str_repeat('d', 64), $this->start, null, Fixture::ref('price', 'token-v2'), 'v2'];
        $new = $this->app->make(ConfigureFunding::class)->setConsent(
            $this->proof(ConfigureFunding::SET_CONSENT, 'M1', 'lower-cap-M1', ConfigureFunding::consentInput(...$args), 1), 1, ...$args,
        );
        self::assertSame(CommandResultCode::Succeeded, $new->resultCode);
        $fact = $this->revisionFact(CommandJournal::now($this->db), 'approved-postpaid', '200');
        $basis = new PreapprovedBasis($original->id, '200', true, false, $epoch);
        $query = Fixture::query('B');
        $identity = $this->fixture->identity($query, SettleUsage::RECORD, 'record-original', SettleUsage::recordInput($query, $basis, $fact));
        $result = $this->app->make(SettleUsage::class)->record($identity, $query, $basis, $fact);
        $this->assertSplit(['0', '120', '80'], $result);
        self::assertSame('token-v1', $result->commercialMapping['priceRef']['external_id']);
        self::assertSame('120', $this->db->table('trf_consent_windows')->sole()->cap_minor);
        self::assertSame([], $this->app->make(VerifyProjections::class)->verify(Fixture::SPACE));
    }

    public function test_usage_split_checks_at_commit_and_projection_replay_detects_drift(): void
    {
        $this->seedFunding('300', '500');
        $a = $this->revisionReserve('A', 'work-A', '800');
        $at = CommandJournal::now($this->db);
        $result = $this->revisionSettle('A', $a, $this->revisionFact($at, 'fact-A', '500', 'work-A', $a), 'settle-A');
        $this->assertSplit(['500', '0', '0'], $result);
        $revision = (array) $this->db->table('trf_usage_revisions')->sole();
        $revision = array_replace($revision, ['id' => (string) Str::uuid(), 'fact_id' => 'missing-allocation', 'reservation_id' => null]);
        $this->assertUsageSqlState('23514', function () use ($revision): void {
            $this->db->transaction(function () use ($revision): void {
                $this->db->table('trf_usage_revisions')->insert($revision);
                self::assertSame(1, $this->db->table('trf_usage_revisions')->where('id', $revision['id'])->count());
            });
        });
        $allocation = (array) $this->db->table('trf_usage_allocations')->sole();
        $this->assertUsageSqlState('23514', function () use ($allocation): void {
            $this->db->transaction(function () use ($allocation): void {
                $this->db->table('trf_usage_allocations')->insert(array_replace($allocation, [
                    'id' => (string) Str::uuid(), 'slice_key' => 'extra', 'quantity' => '1',
                ]));
                self::assertSame(2, $this->db->table('trf_usage_allocations')->count());
            });
        });
        $this->assertUsageSqlState('55000', fn () => $this->db->table('trf_usage_revisions')->update(['quantity' => '0']));
        $verify = $this->app->make(VerifyProjections::class);
        self::assertSame([], $verify->verify(Fixture::SPACE));
        $this->db->table('trf_pool_balances')->update(['used' => '499']);
        $this->db->table('trf_grants')->update(['used' => '499']);
        $this->db->table('trf_binding_windows')->update(['used' => '499']);
        $this->db->table('trf_consent_windows')->update(['used' => '1']);
        $differences = $verify->verify(Fixture::SPACE);
        self::assertSame(['trf_pool_balances', 'trf_grants', 'trf_binding_windows', 'trf_consent_windows'], array_column($differences, 'table'));
        self::assertSame(['500', '500', '500', '0'], array_column($differences, 'expected'));
        self::assertSame(['499', '499', '499', '1'], array_column($differences, 'actual'));
    }

    private function assertResolutionHistory(DateTimeImmutable $at, ReservationReceipt $hold, AllocationResult $replacement): void
    {
        $allocation = $replacement->unresolvedAllocationId;
        $controller = new ResolutionEvidence(Fixture::query('B'), Fixture::ref('evidence', 'verified-40'), str_repeat('a', 64), Fixture::ref('reason', 'absorbed'));
        $this->fixture->unavailableActions = [ResolveAllocation::ACTION];
        self::assertSame('authority_unavailable', $this->revisionResolve('resolve-B', $allocation, $replacement->digest, $controller)->reason);
        self::assertSame(0, $this->db->table('trf_resolutions')->count());
        $this->fixture->unavailableActions = [];
        self::assertSame('stale', $this->revisionResolve('stale', $allocation, str_repeat('f', 64), $controller)->reason);
        $resolved = $this->revisionResolve('resolve-B', $allocation, $replacement->digest, $controller);
        self::assertSame('40', $resolved->quantity);
        self::assertSame(ResolutionDisposition::PlatformAbsorbed, $resolved->disposition);
        $duplicate = $this->revisionResolve('resolve-B-new-key', $allocation, $replacement->digest, $controller);
        self::assertTrue($duplicate->replayed);
        self::assertSame($resolved->resolutionId, $duplicate->resolutionId);
        self::assertSame(1, $this->db->table('trf_resolutions')->count());
        self::assertJsonStringEqualsJsonString(Fixture::ref('source', 'worker')->key(), $this->db->table('trf_resolutions')->sole()->source_ref);
        self::assertSame('300', $this->revisionCapUsed('M1'));
        $next = $this->revisionFact($at, 'fact-B', '530', 'work-B', $hold, 3, $replacement->digest);
        $latest = $this->revisionCorrect('B', $next, 'correct-B-again');
        $this->assertSplit(['200', '300', '30'], $latest);
        self::assertSame('stale', $this->revisionResolve('old-revision', $allocation, $replacement->digest, $controller)->reason);
        $read = $this->app->make(ReadUsage::class);
        $history = $read->explain($next, 2, Fixture::query('B'));
        self::assertSame(['quantity' => '40', 'disposition' => 'platform_absorbed'], $history['resolution']);
        self::assertFalse($history['current']);
        $this->fixture->unavailableActions = [ReadUsage::EXPLAIN_FUNDING, ReadUsage::EXPLAIN_EVIDENCE];
        $current = $read->explain($next, 3, Fixture::query('B'));
        self::assertTrue($current['current']);
        self::assertArrayNotHasKey('resolution', $current);
        self::assertArrayNotHasKey('payer_ref', $current);
        self::assertArrayNotHasKey('evidence_ref', $current);
        self::assertSame(['reason' => 'fact_unavailable'], $read->explain($next, 3, Fixture::query('A')));
        $this->fixture->unavailableActions = [ReadUsage::EXPLAIN];
        self::assertSame(['reason' => 'authority_unavailable'], $read->explain($next, 2, Fixture::query('B')));
    }

    private function assertUsageSqlState(string $state, callable $write): void
    {
        try {
            $write();
            self::fail("Expected SQLSTATE $state.");
        } catch (Throwable $exception) {
            self::assertTrue(CommandJournal::hasSqlState($exception, $state), $exception->getMessage());
        }
    }

    private function revisionReserve(string $school, string $work, string $maximum, ?array $expected = null): ReservationReceipt
    {
        $query = Fixture::query($school);
        $identity = $this->fixture->identity($query, ReserveUsage::ACTION, $work, ReserveUsage::input($query, $this->meter, $maximum));
        $held = $this->app->make(ReserveUsage::class)->reserve($identity, $query, $this->meter, $maximum);
        self::assertSame(CommandResultCode::Succeeded, $held->command->resultCode, $held->reason ?? '');
        if ($expected !== null) {
            self::assertSame($expected, [$held->includedMax, $held->billableMax]);
        }
        $attempt = 'attempt-'.$work;
        $send = $this->fixture->identity($query, DispatchReservation::AUTHORIZE, 'send-'.$work,
            DispatchReservation::input($query, $held->reservationId, $held->stateVersion, $held->fence, $attempt));
        $dispatch = $this->app->make(DispatchReservation::class)->authorizeDispatch($send, $query, $held->reservationId, $held->stateVersion, $held->fence, $attempt);
        self::assertTrue($dispatch->dispatchAuthorized, $dispatch->reason ?? '');

        return $dispatch;
    }

    private function revisionFact(
        DateTimeImmutable $at, string $id, string $quantity, ?string $work = null, ?ReservationReceipt $hold = null,
        int $revision = 1, ?string $predecessor = null, bool $final = true, array $positions = [],
    ): UsageFact {
        return new UsageFact(Fixture::ref('source', 'worker'), $id, $hold?->attempt, $this->meter, 'token', $quantity, $at,
            $at->modify('+1 millisecond'), Fixture::ref('evidence', 'provider-final'), ['tokens' => $quantity],
            $work, $revision, $predecessor, $hold?->snapshotId, $final, $positions);
    }

    private function revisionSettle(string $school, ReservationReceipt $hold, UsageFact $fact, string $key): AllocationResult
    {
        $query = Fixture::query($school);
        $identity = $this->fixture->identity($query, SettleUsage::SETTLE, $key, SettleUsage::settleInput($query, $hold->reservationId, $fact));

        return $this->app->make(SettleUsage::class)->settle($identity, $query, $hold->reservationId, $fact);
    }

    private function revisionCorrect(string $school, UsageFact $fact, string $key): AllocationResult
    {
        $query = Fixture::query($school);
        $reason = Fixture::ref('reason', 'supplier-replacement');
        $identity = $this->fixture->identity($query, CorrectUsage::ACTION, $key, CorrectUsage::input($query, $fact, $reason));

        return $this->app->make(CorrectUsage::class)->correct($identity, $query, $fact, $reason);
    }

    private function revisionResolve(string $key, string $id, string $digest, ResolutionEvidence $evidence): ResolutionReceipt
    {
        $disposition = ResolutionDisposition::PlatformAbsorbed;
        $identity = $this->fixture->identity($evidence->controller, ResolveAllocation::ACTION, $key, ResolveAllocation::input($id, $digest, $disposition, $evidence));

        return $this->app->make(ResolveAllocation::class)->resolveAllocation($identity, $id, $digest, $disposition, $evidence);
    }

    private function assertSplit(array $split, AllocationResult $result): void
    {
        self::assertSame(CommandResultCode::Succeeded, $result->command->resultCode, $result->reason ?? '');
        self::assertSame($split, [$result->included, $result->billable, $result->unresolved]);
    }

    private function revisionCapUsed(string $payer): string
    {
        return $this->db->table('trf_consent_windows')->where('payer_ref', Fixture::ref('payer', $payer)->key())->sole()->used;
    }

    private function revisionChangePayer(DateTimeImmutable $at): void
    {
        $basis = Fixture::ref('basis', 'M2');
        $payer = Fixture::ref('payer', 'M2');
        $evidence = Fixture::ref('evidence', 'M2-agreement');
        $args = ['M2-bucket', $basis, $payer, $payer, Fixture::ref('agreement', 'M2'), '1', Fixture::ref('component', 'overage'),
            $this->meter, 'token', '900', $this->calendar, 'postpaid', $evidence, str_repeat('c', 64), $at, null,
            Fixture::ref('price', 'token-v2'), 'v2'];
        $consent = $this->app->make(ConfigureFunding::class)->setConsent(
            $this->proof(ConfigureFunding::SET_CONSENT, 'M2', 'consent-M2', ConfigureFunding::consentInput(...$args)), 0, ...$args,
        );
        self::assertSame(CommandResultCode::Succeeded, $consent->resultCode);
        $version = $this->db->table('trf_plan_versions')->sole()->id;
        $query = Fixture::query('B');
        $included = Fixture::ref('basis', 'M1');
        $input = AssignPlan::input($version, $query->beneficiary, $at, null, $evidence, slot: 'B',
            fundingMode: FundingMode::Direct, includedBasis: $included, overageBasis: $basis, payer: $payer);
        $result = $this->app->make(AssignPlan::class)->assign(
            Fixture::SPACE, 'B', $version, $query->beneficiary, $at, null, 1, 'reassign-B',
            $this->proof(AssignPlan::ACTION, 'B', 'reassign-B', $input, 1), $evidence,
            slot: 'B', fundingMode: FundingMode::Direct, includedBasis: $included, overageBasis: $basis, payer: $payer,
        );
        self::assertNull($result->rejection);
        self::assertSame('M2', $this->app->make(DecideAccess::class)->decide($query)->payerRef?->externalId);
    }
}
