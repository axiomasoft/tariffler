<?php

declare(strict_types=1);

namespace Tariffler\Quotas\Tests\Postgres;

use DateTimeImmutable;
use Illuminate\Database\PostgresConnection;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Orchestra\Testbench\TestCase;
use Packman\Plugins\Laravel\PluginsServiceProvider;
use RuntimeException;
use Symfony\Component\Process\InputStream;
use Symfony\Component\Process\Process;
use Tariffler\Core\Access\AuthorityHeads;
use Tariffler\Core\Access\DecideAccess;
use Tariffler\Core\Catalog\AssignPlan;
use Tariffler\Core\Catalog\BuiltinFeatureEvaluator;
use Tariffler\Core\Catalog\PublishPlanVersion;
use Tariffler\Core\Data\AdminProof;
use Tariffler\Core\Data\CanonicalJson;
use Tariffler\Core\Database\CentralConnection;
use Tariffler\Core\Enums\CommandResultCode;
use Tariffler\Core\Enums\FundingMode;
use Tariffler\Core\Enums\OverridePolicy;
use Tariffler\Core\Enums\RuleState;
use Tariffler\Core\Storage\CatalogStore;
use Tariffler\Core\Storage\CommandJournal;
use Tariffler\Core\TarifflerServiceProvider;
use Tariffler\Quotas\Contracts\BillableFeed;
use Tariffler\Quotas\Contracts\DeliveryEvidence;
use Tariffler\Quotas\Data\AllocationResult;
use Tariffler\Quotas\Data\BillableWindow;
use Tariffler\Quotas\Data\DeliveryAcknowledgement;
use Tariffler\Quotas\Data\ReservationReceipt;
use Tariffler\Quotas\Data\ResolutionEvidence;
use Tariffler\Quotas\Data\ResolutionReceipt;
use Tariffler\Quotas\Data\SourcePosition;
use Tariffler\Quotas\Data\UsageFact;
use Tariffler\Quotas\Delivery\DeliveryDigest;
use Tariffler\Quotas\Delivery\RecordSourceInput;
use Tariffler\Quotas\Delivery\SealWindow;
use Tariffler\Quotas\Enums\AllocationKind;
use Tariffler\Quotas\Enums\PoolMode;
use Tariffler\Quotas\Enums\ResolutionDisposition;
use Tariffler\Quotas\Funding\ConfigureFunding;
use Tariffler\Quotas\Funding\FundingCalendar;
use Tariffler\Quotas\Funding\GrantLedger;
use Tariffler\Quotas\QuotasServiceProvider;
use Tariffler\Quotas\Storage\QuotaStore;
use Tariffler\Quotas\Storage\VerifyProjections;
use Tariffler\Quotas\Tests\Concurrency\ReservationHarness as Fixture;
use Tariffler\Quotas\Usage\CorrectionPlanner;
use Tariffler\Quotas\Usage\CorrectUsage;
use Tariffler\Quotas\Usage\DispatchReservation;
use Tariffler\Quotas\Usage\ReadUsage;
use Tariffler\Quotas\Usage\ReserveUsage;
use Tariffler\Quotas\Usage\ResolveAllocation;
use Tariffler\Quotas\Usage\SettleUsage;
use Tariffler\Testkit\Barrier;
use Throwable;

require_once __DIR__.'/../Concurrency/ReservationHarness.php';

final class ResolveAllocationQ07bPostgresTest extends TestCase
{
    private PostgresConnection $db;

    private PostgresConnection $direct;

    private Fixture $fixture;

    private string $schema;

    private string $meter;

    private string $pool;

    private ?string $grant1Id = null;

    private string $windowM1Id;

    private string $windowM2Id;

    private FundingCalendar $calendar;

    private DateTimeImmutable $periodStart;

    private DateTimeImmutable $periodEnd;

    private DateTimeImmutable $factTime;

    /** @var list<Process> */
    private array $workers = [];

    protected function getPackageProviders($app): array
    {
        return [PluginsServiceProvider::class, TarifflerServiceProvider::class, QuotasServiceProvider::class];
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->schema = 'q07b_'.bin2hex(random_bytes(6));
        DB::connection('pgsql')->statement("CREATE SCHEMA $this->schema");
        DB::connection('pgsql')->statement('CREATE EXTENSION IF NOT EXISTS btree_gist WITH SCHEMA public');
        DB::purge('pgsql');
        $this->fixture = Fixture::configure($this->app, $this->schema);
        $this->db = CentralConnection::database();
        $this->direct = CentralConnection::database(direct: true);
        $this->app->make('migrator')->path(dirname(__DIR__, 3).'/core/database/migrations');
        $this->app->make('migrator')->path(dirname(__DIR__, 2).'/database/migrations');
        self::assertSame(0, Artisan::call('migrate', ['--database' => 'pgsql::direct', '--force' => true]), Artisan::output());
        $this->calendar = new FundingCalendar(Fixture::ref('calendar', 'utc'), 'v1', 'UTC');
    }

    protected function tearDown(): void
    {
        try {
            if (isset($this->direct)) {
                while ($this->db->transactionLevel() > 0) {
                    $this->db->rollBack();
                }
                foreach ($this->workers as $worker) {
                    $worker->stop(0);
                }
                DB::purge('pgsql::direct');
                if ($this->db->table('trf_pools')->where('mode', PoolMode::Capacity->value)->exists()) {
                    // The pre-capacity schema cannot represent a populated capacity pool.
                    $this->db->statement("DROP SCHEMA $this->schema CASCADE");
                } else {
                    self::assertSame(0, Artisan::call('migrate:reset', ['--database' => 'pgsql', '--force' => true]), Artisan::output());
                    $this->db->getSchemaBuilder()->dropIfExists('migrations');
                    $this->db->statement("DROP SCHEMA $this->schema");
                }
                DB::purge('pgsql');
            }
        } finally {
            parent::tearDown();
        }
    }

    /**
     * Z5 / E3.3/resolve-excess (540 over 200+300):
     * - Settle A=800 (800+0), B=500 (200+300) at M1 -> 1 outbox line (qty=300, export_revision=1).
     * - Switch payer for B to M2.
     * - Correct B to 540 -> [200, 300, 40], reason=above_original_maximum, NO automatic charge (outbox still 1 line qty=300).
     * - Window stays open; SealWindow rejects with unresolved_allocation.
     * - Unauthorized resolve -> authority_unavailable, trf_resolutions=0, window still blocked.
     * - Foreign subject, wrong digest, and confirmed slice (included/billable) -> rejected, trf_resolutions=0.
     * - Confirmed platform_absorbed resolution for 40 -> applied once, replay same/new key -> replayed=true, conflict -> rejected.
     * - Append-only guard blocks UPDATE on trf_resolutions (SQLSTATE 55000).
     * - SealWindow succeeds after resolution with out_through=1 (only 300, no extra charge for 40).
     * - Subsequent rev3 (530 -> 200+300+30) leaves rev2 resolution in history, blocks resolving old 40 (stale), blocks seal again.
     */
    public function test_z5_resolve_excess_540_authority_gates_single_resolution_no_auto_charge_and_seal_lifecycle(): void
    {
        $verify = $this->app->make(VerifyProjections::class);
        $source = Fixture::ref('source', 'worker');
        $this->seedFunding('300', '1000', PoolMode::FiniteGrants, withRequiredInput: true);

        $posA = new SourcePosition($this->windowM1Id, 'worker/period-1', '1', hash('sha256', 'fact-A'));
        $posB1 = new SourcePosition($this->windowM1Id, 'worker/period-1', '2', hash('sha256', 'fact-B-500'));
        $posB2 = new SourcePosition($this->windowM1Id, 'worker/period-1', '3', hash('sha256', 'fact-B-540'));
        $posB3 = new SourcePosition($this->windowM1Id, 'worker/period-1', '4', hash('sha256', 'fact-B-530'));

        $a = $this->reserveAndDispatch('A', 'work-A', '800');
        $b = $this->reserveAndDispatch('B', 'work-B', '500', ['200', '300']);

        $settledA = $this->settle('A', $a, $this->fact('fact-A', '800', 'work-A', $a, positions: [$posA]), 'settle-A');
        self::assertSame(CommandResultCode::Succeeded, $settledA->command->resultCode, $settledA->reason ?? '');
        self::assertSame(['800', '0', '0'], [$settledA->included, $settledA->billable, $settledA->unresolved]);

        $rev1 = $this->settle('B', $b, $this->fact('fact-B', '500', 'work-B', $b, positions: [$posB1]), 'settle-B');
        self::assertSame(CommandResultCode::Succeeded, $rev1->command->resultCode, $rev1->reason ?? '');
        self::assertSame(['200', '300', '0'], [$rev1->included, $rev1->billable, $rev1->unresolved]);
        self::assertSame('M1', $rev1->payer?->externalId);

        // Switch payer for B from M1 to M2 before correction.
        $this->switchPayerToM2();

        // Correct B: 500 -> 540. Expect 200+300 confirmed and 40 unresolved without automatic extra charge.
        $fact2 = $this->fact('fact-B', '540', 'work-B', $b, 2, $rev1->digest, positions: [$posB2]);
        $purePlan = $this->computePureCorrectionPlan($rev1->revisionId, $b->snapshotId, $fact2);
        self::assertTrue($purePlan['ok']);
        self::assertSame('200', $purePlan['included']);
        self::assertSame('300', $purePlan['billable']);
        self::assertSame('40', $purePlan['unresolved']);
        self::assertSame('above_original_maximum', $purePlan['reason']);
        self::assertSame('0', $purePlan['billable_delta']);
        self::assertNull($purePlan['export_quantity']);
        self::assertSame(0, $purePlan['new_billable_lines']);
        self::assertNull($purePlan['outbox']);

        $rev2 = $this->correct('B', $fact2, 'correct-B-540', $purePlan['correction_version'], 1, $rev1->digest);
        self::assertSame(CommandResultCode::Succeeded, $rev2->command->resultCode, $rev2->reason ?? '');
        self::assertSame(['200', '300', '40'], [$rev2->included, $rev2->billable, $rev2->unresolved]);
        self::assertSame('above_original_maximum', $rev2->reason);
        self::assertSame('0', $rev2->billable_delta);
        self::assertNull($rev2->export_quantity);
        self::assertSame(0, $rev2->new_billable_lines);
        self::assertSame('M1', $rev2->payer?->externalId);
        self::assertNotNull($rev2->unresolvedAllocationId);

        // Verify confirmed and disputed shares are stored separately; NO new outbox row was emitted.
        $allocs = $this->db->table('trf_usage_allocations')->where('usage_revision_id', $rev2->revisionId)->get()->all();
        $byKind = [];
        foreach ($allocs as $alloc) {
            $byKind[$alloc->kind] = $alloc;
        }
        self::assertCount(3, $allocs);
        self::assertSame('200', $byKind[AllocationKind::Included->value]->quantity);
        self::assertSame('300', $byKind[AllocationKind::Billable->value]->quantity);
        self::assertSame('40', $byKind[AllocationKind::Unresolved->value]->quantity);
        self::assertSame('above_original_maximum', $byKind[AllocationKind::Unresolved->value]->reason);
        self::assertSame(1, $this->db->table('trf_outbox')->count());
        self::assertSame('300', $this->db->table('trf_outbox')->sole()->quantity);
        self::assertSame('300', $this->capUsed('M1'));
        self::assertSame('0', $this->capUsed('M2'));

        // Prepare source attestation and delivery ack for the single existing outbox line (qty=300).
        $inputs = $this->app->make(RecordSourceInput::class);
        $watermark = $this->periodEnd->modify('+1 day');
        $pairs = [
            [$posA->sequence, $posA->digest],
            [$posB1->sequence, $posB1->digest],
            [$posB2->sequence, $posB2->digest],
        ];
        self::assertTrue($inputs->attest(Fixture::SPACE, $this->windowM1Id, 'worker/period-1', $source, 1, '1', '3', '3',
            DeliveryDigest::pairs($pairs), $watermark));
        $feed = $this->app->make(BillableFeed::class);
        $m1Windows = array_values(array_filter(
            $feed->listWindows(Fixture::SPACE),
            fn (BillableWindow $window): bool => $window->id === $this->windowM1Id,
        ));
        self::assertCount(1, $m1Windows);
        [$feedWindow] = $m1Windows;
        [$outboxLine] = $feed->readAfter($feedWindow);
        $acks = new Q07bAcknowledgements([[$outboxLine->outSeq, $outboxLine->digest]]);
        $this->app->instance(DeliveryEvidence::class, $acks);
        $seal = $this->app->make(SealWindow::class);

        // Window MUST stay open and refuse sealing while 40 is unresolved.
        self::assertSame('open', $this->db->table('trf_stream_windows')->where('id', $this->windowM1Id)->value('status'));
        self::assertSame('unresolved_allocation', $seal->seal(Fixture::SPACE, $this->windowM1Id)->reason);

        $digest = (string) $rev2->digest;
        $unresolvedId = (string) $rev2->unresolvedAllocationId;
        $evidenceDigest = hash('sha256', 'verified-excess-40');
        $controller = new ResolutionEvidence(
            Fixture::query('B'),
            Fixture::ref('evidence', 'verified-40'),
            $evidenceDigest,
            Fixture::ref('reason', 'absorbed'),
        );

        // 1. Unauthorized decision -> authority_unavailable, 0 rows, window still open and blocked.
        $this->fixture->unavailableActions = [ResolveAllocation::ACTION];
        $denied = $this->resolve('resolve-B-40', $unresolvedId, $digest, $controller);
        self::assertSame(CommandResultCode::Rejected, $denied->command->resultCode);
        self::assertSame('authority_unavailable', $denied->reason);
        self::assertNull($denied->resolutionId);
        self::assertSame(0, $this->db->table('trf_resolutions')->count());
        self::assertSame('unresolved_allocation', $seal->seal(Fixture::SPACE, $this->windowM1Id)->reason);
        $this->fixture->unavailableActions = [];

        // 2. Foreign subject (A) -> stale, 0 rows.
        $foreignEvidence = new ResolutionEvidence(
            Fixture::query('A'),
            Fixture::ref('evidence', 'verified-40'),
            $evidenceDigest,
            Fixture::ref('reason', 'absorbed'),
        );
        $foreign = $this->resolve('resolve-foreign-A', $unresolvedId, $digest, $foreignEvidence);
        self::assertSame(CommandResultCode::Rejected, $foreign->command->resultCode);
        self::assertSame('stale', $foreign->reason);
        self::assertSame(0, $this->db->table('trf_resolutions')->count());

        // 3. Stale revision digest -> stale, 0 rows.
        $wrongDigest = $this->resolve('resolve-stale-digest', $unresolvedId, str_repeat('f', 64), $controller);
        self::assertSame(CommandResultCode::Rejected, $wrongDigest->command->resultCode);
        self::assertSame('stale', $wrongDigest->reason);
        self::assertSame(0, $this->db->table('trf_resolutions')->count());

        // 4. Attempt to resolve a confirmed slice (included / billable) -> conflict, 0 rows.
        $resolveIncluded = $this->resolve('resolve-included', $byKind[AllocationKind::Included->value]->id, $digest, $controller);
        self::assertSame(CommandResultCode::Rejected, $resolveIncluded->command->resultCode);
        self::assertSame('conflict', $resolveIncluded->reason);
        $resolveBillable = $this->resolve('resolve-billable', $byKind[AllocationKind::Billable->value]->id, $digest, $controller);
        self::assertSame(CommandResultCode::Rejected, $resolveBillable->command->resultCode);
        self::assertSame('conflict', $resolveBillable->reason);
        self::assertSame(0, $this->db->table('trf_resolutions')->count());

        // 5. Confirmed platform_absorbed resolution for 40 -> applied once; uppercase UUID also normalized.
        $resolved = $this->resolve('resolve-B-40', strtoupper($unresolvedId), $digest, $controller);
        self::assertSame(CommandResultCode::Succeeded, $resolved->command->resultCode, $resolved->reason ?? '');
        self::assertSame('40', $resolved->quantity);
        self::assertSame(ResolutionDisposition::PlatformAbsorbed, $resolved->disposition);
        self::assertFalse($resolved->replayed);
        self::assertSame(1, $this->db->table('trf_resolutions')->count());

        // Still NO automatic extra charge: billable=300, outbox=1 line (qty=300), M2=0.
        self::assertSame('300', $this->capUsed('M1'));
        self::assertSame('0', $this->capUsed('M2'));
        self::assertSame(1, $this->db->table('trf_outbox')->count());

        // 6. Replay with SAME command key and NEW command key -> replayed=true, same resolutionId, 1 row.
        $replaySame = $this->resolve('resolve-B-40', $unresolvedId, $digest, $controller);
        self::assertTrue($replaySame->replayed);
        self::assertSame($resolved->resolutionId, $replaySame->resolutionId);

        $replayNew = $this->resolve('resolve-B-40-repeat', $unresolvedId, $digest, $controller);
        self::assertTrue($replayNew->replayed);
        self::assertSame($resolved->resolutionId, $replayNew->resolutionId);
        self::assertSame(1, $this->db->table('trf_resolutions')->count());

        // 7. Conflicting evidence under same key -> IdempotencyConflict; under new key -> conflict.
        $conflictEvidence = new ResolutionEvidence(
            Fixture::query('B'),
            Fixture::ref('evidence', 'different-evidence'),
            hash('sha256', 'different-payload'),
            Fixture::ref('reason', 'absorbed'),
        );
        $conflictSameKey = $this->resolve('resolve-B-40', $unresolvedId, $digest, $conflictEvidence);
        self::assertSame(CommandResultCode::IdempotencyConflict, $conflictSameKey->command->resultCode);
        $conflictNewKey = $this->resolve('resolve-B-40-conflict', $unresolvedId, $digest, $conflictEvidence);
        self::assertSame(CommandResultCode::Rejected, $conflictNewKey->command->resultCode);
        self::assertSame('conflict', $conflictNewKey->reason);
        self::assertSame(1, $this->db->table('trf_resolutions')->count());

        // 8. Append-only guard: UPDATE on trf_resolutions fails with SQLSTATE 55000.
        $this->assertSqlState('55000', fn () => $this->db->table('trf_resolutions')->update(['quantity' => '1']));

        // 9. Window CAN now be sealed with out_through='1' (only the 300 billable line, no charge for 40).
        $sealed = $seal->seal(Fixture::SPACE, $this->windowM1Id);
        self::assertNotNull($sealed->manifest, $sealed->reason ?? '');
        self::assertSame('1', $sealed->manifest->outThrough);
        self::assertSame('1', $sealed->manifest->billsCount);
        self::assertSame('sealed', $this->db->table('trf_stream_windows')->where('id', $this->windowM1Id)->value('status'));

        // 10. New revision (530 -> 200+300+30): old resolution stays on rev2 history; old allocation is stale; window reopens and blocks seal.
        $fact3 = $this->fact('fact-B', '530', 'work-B', $b, 3, $rev2->digest, positions: [$posB3]);
        $rev3 = $this->correct('B', $fact3, 'correct-B-530');
        self::assertSame(CommandResultCode::Succeeded, $rev3->command->resultCode, $rev3->reason ?? '');
        self::assertSame(['200', '300', '30'], [$rev3->included, $rev3->billable, $rev3->unresolved]);
        self::assertSame('open', $this->db->table('trf_stream_windows')->where('id', $this->windowM1Id)->value('status'));
        self::assertSame('stale', $this->resolve('resolve-old-rev2', $unresolvedId, $digest, $controller)->reason);
        self::assertSame('unresolved_allocation', $seal->seal(Fixture::SPACE, $this->windowM1Id)->reason);

        $read = $this->app->make(ReadUsage::class);
        $explainRev2 = $read->explain($fact3, 2, Fixture::query('B'));
        self::assertFalse($explainRev2['current']);
        self::assertSame(['quantity' => '40', 'disposition' => 'platform_absorbed'], $explainRev2['resolution']);
        $explainRev3 = $read->explain($fact3, 3, Fixture::query('B'));
        self::assertTrue($explainRev3['current']);
        self::assertSame('30', $explainRev3['unresolved']);
        self::assertArrayNotHasKey('resolution', $explainRev3);
        self::assertSame([], $verify->verify(Fixture::SPACE));
    }

    /**
     * E3.3/freed-and-spent (finite_grants):
     * - Pool 200 (lot-1), consent cap 300 (M1).
     * - A reserves 500 (200+300), settles 100 -> frees 100 included + 300 billable.
     * - B reserves and settles 100 from the freed remainder in lot-1.
     * - Issue a second grant lot-2 (100) to the same pool.
     * - Correct A to 150 -> [100, 0, 50], reason=original_capacity_unavailable, export_quantity=null, new_billable_lines=0.
     * - B's 100 is untouched, lot-2 is untouched, M1 cap=0, trf_outbox=0, window blocked by unresolved_allocation.
     */
    public function test_e3_3_freed_and_spent_finite_grants_preserves_other_participant_and_blocks_seal(): void
    {
        $verify = $this->app->make(VerifyProjections::class);
        $this->seedFunding('300', '200', PoolMode::FiniteGrants, withRequiredInput: false);

        $a = $this->reserveAndDispatch('A', 'work-A', '500', ['200', '300']);
        $rev1 = $this->settle('A', $a, $this->fact('fact-A', '100', 'work-A', $a), 'settle-A');
        self::assertSame(CommandResultCode::Succeeded, $rev1->command->resultCode);
        self::assertSame(['100', '0', '0'], [$rev1->included, $rev1->billable, $rev1->unresolved]);
        self::assertSame('0', $this->db->table('trf_pool_balances')->sole()->held);
        self::assertSame('100', $this->db->table('trf_pool_balances')->sole()->used);
        self::assertSame('0', $this->db->table('trf_consent_windows')->sole()->held);

        // B claims the freed 100 from lot-1.
        $b = $this->reserveAndDispatch('B', 'work-B', '100', ['100', '0']);
        $settledB = $this->settle('B', $b, $this->fact('fact-B', '100', 'work-B', $b), 'settle-B');
        self::assertSame(CommandResultCode::Succeeded, $settledB->command->resultCode);
        self::assertSame(['100', '0', '0'], [$settledB->included, $settledB->billable, $settledB->unresolved]);
        self::assertSame('200', $this->db->table('trf_grants')->where('id', $this->grant1Id)->sole()->used);

        // Issue a new grant lot-2 (100) into the same pool; A must NOT draw from lot-2 on correction.
        $grantArgs = ['lot-2', Fixture::ref('owner', 'M1'), '1', '100', $this->periodStart, $this->periodEnd, Fixture::ref('evidence', 'lot-2')];
        $grant2Receipt = $this->app->make(GrantLedger::class)->issueGrant(
            $this->proof(GrantLedger::ISSUE_GRANT, $this->pool, 'grant-2', GrantLedger::issueInput(...$grantArgs)),
            ...$grantArgs,
        );
        self::assertSame(CommandResultCode::Succeeded, $grant2Receipt->resultCode);
        $grant2Id = (string) $grant2Receipt->resultRef;

        $fact2 = $this->fact('fact-A', '150', 'work-A', $a, 2, $rev1->digest);
        $purePlan = $this->computePureCorrectionPlan($rev1->revisionId, $a->snapshotId, $fact2);
        self::assertTrue($purePlan['ok']);
        self::assertSame('100', $purePlan['included']);
        self::assertSame('0', $purePlan['billable']);
        self::assertSame('50', $purePlan['unresolved']);
        self::assertSame('original_capacity_unavailable', $purePlan['reason']);
        self::assertNull($purePlan['export_quantity']);
        self::assertSame(0, $purePlan['new_billable_lines']);
        self::assertSame([], $purePlan['movements']);

        $rev2 = $this->correct('A', $fact2, 'correct-A-150', $purePlan['correction_version'], 1, $rev1->digest);
        self::assertSame(CommandResultCode::Succeeded, $rev2->command->resultCode, $rev2->reason ?? '');
        self::assertSame(['100', '0', '50'], [$rev2->included, $rev2->billable, $rev2->unresolved]);
        self::assertSame('original_capacity_unavailable', $rev2->reason);
        self::assertNull($rev2->export_quantity);
        self::assertSame(0, $rev2->new_billable_lines);

        // Verify B's 100 was not taken, lot-2 was not touched, no billable charge emitted, seal blocked.
        self::assertSame('200', $this->db->table('trf_grants')->where('id', $this->grant1Id)->sole()->used);
        self::assertSame('0', $this->db->table('trf_grants')->where('id', $grant2Id)->sole()->used);
        self::assertSame('100', $this->db->table('trf_binding_windows')->where('sublimit_key', 'A')->value('used'));
        self::assertSame('100', $this->db->table('trf_binding_windows')->where('sublimit_key', 'B')->value('used'));
        self::assertSame('200', $this->db->table('trf_pool_balances')->sole()->used);
        self::assertSame('0', $this->capUsed('M1'));
        self::assertSame(0, $this->db->table('trf_outbox')->count());
        self::assertSame('unresolved_allocation', $this->app->make(SealWindow::class)->seal(Fixture::SPACE, $this->windowM1Id)->reason);
        self::assertSame([], $verify->verify(Fixture::SPACE));
    }

    /**
     * E3.3/freed-and-spent (capacity pool mode without finite grants):
     * - Capacity pool 200, consent cap 300.
     * - A reserves 500, settles 100 -> frees 100.
     * - B reserves and settles 100 from the freed capacity.
     * - A corrects to 150 -> [100, 0, 50], reason=original_capacity_unavailable, B untouched, 0 outbox lines.
     */
    public function test_e3_3_freed_and_spent_capacity_pool_preserves_other_participant(): void
    {
        $verify = $this->app->make(VerifyProjections::class);
        $this->seedFunding('300', '200', PoolMode::Capacity, withRequiredInput: false);

        $a = $this->reserveAndDispatch('A', 'work-A', '500', ['200', '300']);
        $rev1 = $this->settle('A', $a, $this->fact('fact-A', '100', 'work-A', $a), 'settle-A');
        self::assertSame(['100', '0', '0'], [$rev1->included, $rev1->billable, $rev1->unresolved]);

        $b = $this->reserveAndDispatch('B', 'work-B', '100', ['100', '0']);
        $settledB = $this->settle('B', $b, $this->fact('fact-B', '100', 'work-B', $b), 'settle-B');
        self::assertSame(['100', '0', '0'], [$settledB->included, $settledB->billable, $settledB->unresolved]);

        $fact2 = $this->fact('fact-A', '150', 'work-A', $a, 2, $rev1->digest);
        $rev2 = $this->correct('A', $fact2, 'correct-A-150-cap');
        self::assertSame(CommandResultCode::Succeeded, $rev2->command->resultCode, $rev2->reason ?? '');
        self::assertSame(['100', '0', '50'], [$rev2->included, $rev2->billable, $rev2->unresolved]);
        self::assertSame('original_capacity_unavailable', $rev2->reason);
        self::assertNull($rev2->export_quantity);
        self::assertSame(0, $rev2->new_billable_lines);
        self::assertSame('200', $this->db->table('trf_pool_balances')->sole()->used);
        self::assertSame('100', $this->db->table('trf_binding_windows')->where('sublimit_key', 'B')->value('used'));
        self::assertSame('0', $this->capUsed('M1'));
        self::assertSame(0, $this->db->table('trf_outbox')->count());
        self::assertSame([], $verify->verify(Fixture::SPACE));
    }

    /**
     * Transaction crash BEFORE commit, crash AFTER commit, and 2-process concurrent race on ResolveAllocation:
     * - BEFORE INSERT trigger on trf_resolutions raises SQLSTATE P0001 -> full rollback, retry same key succeeds.
     * - Worker commits resolveAllocation, prints 'committed', exits 1 before returning -> parent retry returns replayed=true.
     * - Two concurrent PG19 processes race on resolveAllocation (identical replay and conflicting evidence) -> exactly 1 row.
     */
    public function test_resolve_allocation_crash_before_commit_after_commit_and_concurrent_race(): void
    {
        $verify = $this->app->make(VerifyProjections::class);
        $this->seedFunding('900', '1000', PoolMode::FiniteGrants, withRequiredInput: false);

        $a = $this->reserveAndDispatch('A', 'work-A', '800');
        $b = $this->reserveAndDispatch('B', 'work-B', '500', ['200', '300']);
        $this->settle('A', $a, $this->fact('fact-A', '800', 'work-A', $a), 'settle-A');
        $rev1 = $this->settle('B', $b, $this->fact('fact-B', '500', 'work-B', $b), 'settle-B');
        $rev2 = $this->correct('B', $this->fact('fact-B', '540', 'work-B', $b, 2, $rev1->digest), 'correct-B-540');
        self::assertSame(['200', '300', '40'], [$rev2->included, $rev2->billable, $rev2->unresolved]);
        $unresolvedId = (string) $rev2->unresolvedAllocationId;
        $digest = (string) $rev2->digest;
        $evidenceDigest = hash('sha256', 'crash-verified-40');
        $evidence = new ResolutionEvidence(
            Fixture::query('B'),
            Fixture::ref('evidence', 'crash-40'),
            $evidenceDigest,
            Fixture::ref('reason', 'absorbed'),
        );

        // 1. Crash BEFORE commit via PG19 BEFORE INSERT trigger on trf_resolutions.
        $table = $this->db->getQueryGrammar()->wrapTable('trf_resolutions');
        $this->db->statement("CREATE FUNCTION q07b_fail_res() RETURNS trigger LANGUAGE plpgsql AS \$\$ BEGIN RAISE EXCEPTION 'q07b abort before commit' USING ERRCODE = 'P0001'; END \$\$");
        $this->db->statement("CREATE TRIGGER q07b_abort_res BEFORE INSERT ON $table FOR EACH ROW EXECUTE FUNCTION q07b_fail_res()");
        try {
            $this->resolve('resolve-crash-before', $unresolvedId, $digest, $evidence);
            self::fail('Expected PG19 transaction abort before commit.');
        } catch (QueryException $error) {
            self::assertSame('P0001', $error->errorInfo[0]);
        } finally {
            $this->db->statement("DROP TRIGGER q07b_abort_res ON $table");
            $this->db->statement('DROP FUNCTION q07b_fail_res()');
        }
        self::assertSame(0, $this->db->table('trf_resolutions')->count());
        self::assertSame(0, $this->db->table('trf_commands')->where('operation_key', 'resolve-crash-before')->count());
        self::assertSame('unresolved_allocation', $this->app->make(SealWindow::class)->seal(Fixture::SPACE, $this->windowM1Id)->reason);

        // 2. Crash AFTER commit via subprocess worker (commits resolution, prints 'committed', exits 1).
        [$worker, $input] = $this->spawnWorker([
            $this->schema, 'B', 'resolve-crash-before', $unresolvedId, $digest,
            'crash-40', $evidenceDigest, 'absorbed', 'crash',
        ]);
        $barrier = new Barrier($worker);
        $barrier->awaitLine('/^\d+$/');
        $input->write("run\n");
        self::assertSame('committed', $barrier->awaitLine('/^committed$/'));
        $input->write("continue\n");
        $input->close();
        $worker->wait();
        self::assertSame(1, $worker->getExitCode());

        // Parent retries SAME command key -> replayed=true, 1 row in trf_resolutions.
        $recovered = $this->resolve('resolve-crash-before', $unresolvedId, $digest, $evidence);
        self::assertTrue($recovered->replayed);
        self::assertSame('40', $recovered->quantity);
        self::assertSame(1, $this->db->table('trf_resolutions')->count());

        // 3. Concurrent 2-process race on a SECOND unresolved fact (fact-B2, 540 -> 40 unresolved).
        $b2 = $this->reserveAndDispatch('B', 'work-B2', '500');
        $rev1B2 = $this->settle('B', $b2, $this->fact('fact-B2', '500', 'work-B2', $b2), 'settle-B2');
        $rev2B2 = $this->correct('B', $this->fact('fact-B2', '540', 'work-B2', $b2, 2, $rev1B2->digest), 'correct-B2-540');
        self::assertSame('40', $rev2B2->unresolved);
        $u2Id = (string) $rev2B2->unresolvedAllocationId;
        $u2Digest = (string) $rev2B2->digest;
        $ev2a = hash('sha256', 'race-evidence-A');
        $ev2b = hash('sha256', 'race-evidence-B');

        [$w1, $in1] = $this->spawnWorker([
            $this->schema, 'B', 'race-resolve-1', $u2Id, $u2Digest,
            'race-ev-a', $ev2a, 'absorbed', 'none',
        ]);
        [$w2, $in2] = $this->spawnWorker([
            $this->schema, 'B', 'race-resolve-2', $u2Id, $u2Digest,
            'race-ev-b', $ev2b, 'absorbed', 'none',
        ]);
        (new Barrier($w1))->awaitLine('/^\d+$/');
        (new Barrier($w2))->awaitLine('/^\d+$/');
        $in1->write("run\n");
        $in2->write("run\n");
        $in1->close();
        $in2->close();
        $w1->wait();
        $w2->wait();
        self::assertSame(0, $w1->getExitCode(), $w1->getErrorOutput());
        self::assertSame(0, $w2->getExitCode(), $w2->getErrorOutput());

        $r1Lines = array_values(array_filter(explode("\n", trim($w1->getOutput()))));
        $r2Lines = array_values(array_filter(explode("\n", trim($w2->getOutput()))));
        /** @var array{code: string, reason: ?string, resolution_id: ?string} $r1 */
        $r1 = json_decode((string) end($r1Lines), true, flags: JSON_THROW_ON_ERROR);
        /** @var array{code: string, reason: ?string, resolution_id: ?string} $r2 */
        $r2 = json_decode((string) end($r2Lines), true, flags: JSON_THROW_ON_ERROR);
        $codes = [$r1['code'], $r2['code']];
        sort($codes);
        self::assertSame([CommandResultCode::Rejected->value, CommandResultCode::Succeeded->value], $codes);
        $loser = $r1['code'] === CommandResultCode::Rejected->value ? $r1 : $r2;
        self::assertSame('conflict', $loser['reason']);
        self::assertSame(1, $this->db->table('trf_resolutions')->where('allocation_id', $u2Id)->count());
        self::assertSame([], $verify->verify(Fixture::SPACE));
    }

    /**
     * Regression test for ResolveAllocation using SettlePlanner::sameWindowSet():
     * If a snapshot references a window ID that is no longer present (even if replaced with a different window),
     * ResolveAllocation rejects with stream_window_unavailable without inserting into trf_resolutions.
     */
    public function test_resolve_allocation_rejects_mismatched_snapshot_window_set(): void
    {
        $this->seedFunding('300', '1000', PoolMode::FiniteGrants, withRequiredInput: false);
        $a = $this->reserveAndDispatch('A', 'work-A', '800');
        $b = $this->reserveAndDispatch('B', 'work-B', '500', ['200', '300']);
        $this->settle('A', $a, $this->fact('fact-A', '800', 'work-A', $a), 'settle-A');
        $rev1 = $this->settle('B', $b, $this->fact('fact-B', '500', 'work-B', $b), 'settle-B');
        $rev2 = $this->correct('B', $this->fact('fact-B', '540', 'work-B', $b, 2, $rev1->digest), 'correct-B-540');

        // Inject a duplicate window entry into the snapshot body with matching digest so count mismatch occurs (2 vs 1 locked).
        $snapTable = $this->db->getQueryGrammar()->wrapTable('trf_decision_snapshots');
        $this->db->statement('ALTER TABLE '.$snapTable.' DISABLE TRIGGER USER');
        try {
            $row = $this->db->table('trf_decision_snapshots')->where('id', $b->snapshotId)->sole();
            $body = CanonicalJson::decodeStoredObject($row->body);
            $body->windows[] = (object) (array) $body->windows[0];
            $newBody = CanonicalJson::encodeStoredObject($body);
            $this->db->table('trf_decision_snapshots')
                ->where('id', $b->snapshotId)
                ->update(['body' => $newBody, 'digest' => hash('sha256', $newBody)]);
        } finally {
            $this->db->statement('ALTER TABLE '.$snapTable.' ENABLE TRIGGER USER');
        }

        $evidence = new ResolutionEvidence(
            Fixture::query('B'),
            Fixture::ref('evidence', 'verified-window'),
            hash('sha256', 'verified-window'),
            Fixture::ref('reason', 'absorbed'),
        );
        $result = $this->resolve('resolve-bad-windows', (string) $rev2->unresolvedAllocationId, (string) $rev2->digest, $evidence);
        self::assertSame(CommandResultCode::Rejected, $result->command->resultCode);
        self::assertSame('stream_window_unavailable', $result->reason);
        self::assertSame(0, $this->db->table('trf_resolutions')->count());
    }

    private function seedFunding(string $cap, string $grantMinor, PoolMode $mode, bool $withRequiredInput): void
    {
        $now = CommandJournal::now($this->db);
        $this->periodStart = $now->modify('-1 hour');
        $this->periodEnd = $now->modify('+2 hours');
        $this->factTime = $now;

        $this->db->table('trf_spaces')->insert([
            'id' => Fixture::SPACE, 'seller_namespace' => 'fixture', 'seller_type' => 'seller',
            'seller_external_id' => 'seller', 'environment' => 'test', 'namespace' => 'fixture', 'space_key' => 'quotas',
        ]);
        $plan = (string) Str::uuid();
        $feature = (string) Str::uuid();
        $this->db->table('trf_plans')->insert([
            'space_id' => Fixture::SPACE, 'id' => $plan, 'plan_key' => 'school', 'family_key' => 'test', 'title' => 'Tokens',
        ]);
        $this->db->table('trf_features')->insert([
            'space_id' => Fixture::SPACE, 'id' => $feature, 'feature_key' => 'tokens', 'definition_version' => 1,
            'kind' => 'metered', 'requires_context' => false, 'handler_id' => BuiltinFeatureEvaluator::ID,
            'handler_version' => '1', 'config_schema_ref' => Fixture::ref('schema', 'builtin')->key(), 'config_schema_version' => '1',
        ]);
        $draft = $this->app->make(CatalogStore::class)->createDraft(Fixture::SPACE, $plan, 1, terms: [
            'tokens' => ['featureId' => $feature, 'ruleState' => RuleState::Unlimited, 'overridePolicy' => OverridePolicy::Forbidden],
        ]);
        $publisher = $this->app->make(PublishPlanVersion::class);
        $published = $publisher->publish(
            Fixture::SPACE,
            $draft,
            2,
            'publish',
            $this->proof(PublishPlanVersion::ACTION, $draft, 'publish', $publisher->input(Fixture::SPACE, $draft), 2),
        );
        self::assertNull($published->rejection);

        $this->meter = (string) Str::uuid();
        $this->db->table('trf_meters')->insert([
            'space_id' => Fixture::SPACE, 'id' => $this->meter, 'meter_key' => 'token', 'version' => 'v1', 'unit' => 'token',
            'scale' => 0, 'aggregation' => 'additive', 'dimension_schema' => '{}', 'handler_id' => 'tokens',
            'handler_version' => 'v1', 'digest' => str_repeat('a', 64),
        ]);
        $owner = Fixture::ref('owner', 'M1');
        $funding = $this->app->make(ConfigureFunding::class);
        $poolArgs = $mode === PoolMode::Capacity
            ? [$owner, $this->meter, PoolMode::Capacity, $this->calendar, $grantMinor]
            : [$owner, $this->meter, $mode, $this->calendar];
        $poolReceipt = $funding->registerPool(
            $this->proof(ConfigureFunding::REGISTER_POOL, 'pool-M1', 'pool-M1', ConfigureFunding::poolInput(...$poolArgs)),
            ...$poolArgs,
        );
        self::assertSame(CommandResultCode::Succeeded, $poolReceipt->resultCode);
        $this->pool = (string) $poolReceipt->resultRef;

        if ($mode === PoolMode::FiniteGrants) {
            $grantArgs = ['lot-1', $owner, '1', $grantMinor, $this->periodStart, $this->periodEnd, Fixture::ref('evidence', 'lot-1')];
            $grantReceipt = $this->app->make(GrantLedger::class)->issueGrant(
                $this->proof(GrantLedger::ISSUE_GRANT, $this->pool, 'grant-1', GrantLedger::issueInput(...$grantArgs)),
                ...$grantArgs,
            );
            self::assertSame(CommandResultCode::Succeeded, $grantReceipt->resultCode);
            $this->grant1Id = (string) $grantReceipt->resultRef;
        }

        $basisM1 = Fixture::ref('basis', 'M1');
        $payerM1 = Fixture::ref('payer', 'M1');
        $evidence = Fixture::ref('evidence', 'M1-agreement');

        foreach (['A', 'B'] as $school) {
            $subject = Fixture::query($school)->beneficiary;
            $assignInput = AssignPlan::input($draft, $subject, $this->periodStart, null, $evidence,
                slot: $school, fundingMode: FundingMode::Direct, includedBasis: $basisM1, overageBasis: $basisM1, payer: $payerM1);
            $assigned = $this->app->make(AssignPlan::class)->assign(
                Fixture::SPACE, $school, $draft, $subject, $this->periodStart, null, 0, 'assign-'.$school,
                $this->proof(AssignPlan::ACTION, $school, 'assign-'.$school, $assignInput), $evidence,
                slot: $school, fundingMode: FundingMode::Direct, includedBasis: $basisM1, overageBasis: $basisM1, payer: $payerM1,
            );
            self::assertNull($assigned->rejection);

            $bindArgs = [$assigned->resultRef, $basisM1, 'direct', $subject, $this->meter, $this->pool, $this->periodStart, null, $school, '1000', $this->calendar];
            $bindReceipt = $funding->bindPool(
                $this->proof(ConfigureFunding::BIND_POOL, 'bind-'.$school, 'bind-'.$school, ConfigureFunding::bindingInput(...$bindArgs)),
                0, ...$bindArgs,
            );
            self::assertSame(CommandResultCode::Succeeded, $bindReceipt->resultCode);
            $this->seedHead('subject', $subject->key());
        }
        $this->seedHead('stream', AuthorityHeads::STREAM_SCOPE_KEY);

        $consentArgs = ['M1-bucket', $basisM1, $payerM1, $payerM1, Fixture::ref('agreement', 'M1'), '1',
            Fixture::ref('component', 'overage'), $this->meter, 'token', $cap, $this->calendar, 'postpaid',
            $evidence, str_repeat('a', 64), $this->periodStart, null, Fixture::ref('price', 'token-v1'), 'v1'];
        $consentReceipt = $funding->setConsent(
            $this->proof(ConfigureFunding::SET_CONSENT, 'M1', 'consent-M1', ConfigureFunding::consentInput(...$consentArgs)),
            0, ...$consentArgs,
        );
        self::assertSame(CommandResultCode::Succeeded, $consentReceipt->resultCode);

        $this->windowM1Id = (string) Str::uuid();
        $requiredInputs = $withRequiredInput
            ? CanonicalJson::encode((object) ['worker/period-1' => Fixture::ref('source', 'worker')])
            : '{}';
        $this->db->table('trf_stream_windows')->insert([
            'space_id' => Fixture::SPACE,
            'id' => $this->windowM1Id,
            'export_partition' => 'M1',
            'period_ref' => 'period-1',
            'starts_at' => CatalogStore::timestamp($this->periodStart),
            'ends_at' => CatalogStore::timestamp($this->periodEnd),
            'status' => 'open',
            'basis_refs' => CanonicalJson::encode([$basisM1]),
            'required_inputs' => $requiredInputs,
            'seller_ref' => Fixture::ref('seller', 'seller')->key(),
            'environment' => 'test',
            'billium_source_ref' => Fixture::ref('source', 'billium')->key(),
        ]);
        if ($withRequiredInput) {
            $this->db->table('trf_window_sources')->insert([
                'space_id' => Fixture::SPACE,
                'window_id' => $this->windowM1Id,
                'input_partition' => 'worker/period-1',
                'source_ref' => Fixture::ref('source', 'worker')->key(),
            ]);
        }
    }

    private function seedHead(string $kind, string $key): void
    {
        $this->db->table('trf_authority_heads')->insert([
            'space_id' => Fixture::SPACE, 'authority_ref' => Fixture::ref('authority', 'identity')->key(),
            'stream_scope_ref' => Fixture::ref('stream', 'schools')->key(), 'head_kind' => $kind, 'scope_key' => $key,
            'epoch' => 1, 'observed_through' => 1, 'proof_policy_version' => '1', 'blocked' => false, 'stream_gap' => false,
        ]);
    }

    private function switchPayerToM2(): void
    {
        $at = $this->factTime->modify('-1 second');
        $basisM2 = Fixture::ref('basis', 'M2');
        $payerM2 = Fixture::ref('payer', 'M2');
        $evidence = Fixture::ref('evidence', 'M2-agreement');
        $funding = $this->app->make(ConfigureFunding::class);

        $consentArgs = ['M2-bucket', $basisM2, $payerM2, $payerM2, Fixture::ref('agreement', 'M2'), '1',
            Fixture::ref('component', 'overage'), $this->meter, 'token', '900', $this->calendar, 'postpaid',
            $evidence, str_repeat('c', 64), $at, null, Fixture::ref('price', 'token-v2'), 'v2'];
        $consent = $funding->setConsent(
            $this->proof(ConfigureFunding::SET_CONSENT, 'M2', 'consent-M2', ConfigureFunding::consentInput(...$consentArgs)),
            0, ...$consentArgs,
        );
        self::assertSame(CommandResultCode::Succeeded, $consent->resultCode);

        $this->windowM2Id = (string) Str::uuid();
        $this->db->table('trf_stream_windows')->insert([
            'space_id' => Fixture::SPACE,
            'id' => $this->windowM2Id,
            'export_partition' => 'M2',
            'period_ref' => 'period-1',
            'starts_at' => CatalogStore::timestamp($this->periodStart),
            'ends_at' => CatalogStore::timestamp($this->periodEnd),
            'status' => 'open',
            'basis_refs' => CanonicalJson::encode([$basisM2]),
        ]);

        $versionId = (string) $this->db->table('trf_plan_versions')->sole()->id;
        $queryB = Fixture::query('B');
        $includedM1 = Fixture::ref('basis', 'M1');
        $input = AssignPlan::input($versionId, $queryB->beneficiary, $at, null, $evidence, slot: 'B',
            fundingMode: FundingMode::Direct, includedBasis: $includedM1, overageBasis: $basisM2, payer: $payerM2);
        $assigned = $this->app->make(AssignPlan::class)->assign(
            Fixture::SPACE, 'B', $versionId, $queryB->beneficiary, $at, null, 1, 'reassign-B-to-M2',
            $this->proof(AssignPlan::ACTION, 'B', 'reassign-B-to-M2', $input, 1), $evidence,
            slot: 'B', fundingMode: FundingMode::Direct, includedBasis: $includedM1, overageBasis: $basisM2, payer: $payerM2,
        );
        self::assertNull($assigned->rejection);
        self::assertSame('M2', $this->app->make(DecideAccess::class)->decide($queryB)->payerRef?->externalId);
    }

    /** @return array<string, mixed> */
    private function computePureCorrectionPlan(string $headRevisionId, string $snapshotId, UsageFact $fact): array
    {
        $head = $this->db->table('trf_usage_revisions')->where('id', $headRevisionId)->sole();
        $snapRow = $this->db->table('trf_decision_snapshots')->where('id', $snapshotId)->sole();
        $snapshot = CanonicalJson::decodeStoredObject($snapRow->body);
        $parts = $this->db->table('trf_reservation_parts')->where('reservation_id', $head->reservation_id)->orderBy('ordinal')->get()->all();
        /** @var array<string, string> $prior */
        $prior = $this->db->table('trf_usage_allocations')
            ->where('usage_revision_id', $head->id)
            ->where('kind', '<>', 'unresolved')
            ->pluck('quantity', 'slice_key')
            ->all();

        $plannerParts = [];
        $bindingIds = [];
        foreach ($parts as $part) {
            $pool = $part->pool_id !== null ? $this->db->table('trf_pool_balances')->where('pool_id', $part->pool_id)->sole() : null;
            $grant = $part->grant_id !== null ? $this->db->table('trf_grants')->where('id', $part->grant_id)->sole() : null;
            $cap = $part->consent_window_id !== null ? $this->db->table('trf_consent_windows')->where('id', $part->consent_window_id)->sole() : null;
            if ($part->binding_window_id !== null) {
                $bindingIds[] = $part->binding_window_id;
            }
            $plannerParts[] = [
                'id' => $part->id,
                'pool_id' => $part->pool_id,
                'grant_id' => $part->grant_id,
                'binding_window_id' => $part->binding_window_id,
                'consent_window_id' => $part->consent_window_id,
                'included_max' => $part->included_max,
                'billable_max' => $part->billable_max,
                'pool_granted' => $pool?->granted,
                'pool_mode' => $pool?->mode,
                'pool_held' => $pool !== null ? $pool->held : '0',
                'pool_used' => $pool !== null ? $pool->used : '0',
                'grant_free' => $grant !== null ? QuotaStore::free($grant) : null,
                'grant_expires_at' => $grant?->expires_at,
                'grant_voided_at' => $grant?->voided_at,
                'consent_cap_minor' => $cap !== null ? $cap->cap_minor : '0',
                'consent_held' => $cap !== null ? $cap->held : '0',
                'consent_used' => $cap !== null ? $cap->used : '0',
            ];
        }
        $bindingLimits = [];
        foreach ($bindingIds as $winId) {
            $bw = $this->db->table('trf_binding_windows')->where('id', $winId)->sole();
            $bindingLimits[$winId] = ['limit_minor' => $bw->limit_minor, 'held' => $bw->held, 'used' => $bw->used];
        }

        return CorrectionPlanner::plan(
            $fact->quantity,
            $fact->revision,
            $fact->final,
            $fact->predecessorDigest,
            $fact->workRef,
            $fact->attempt,
            $fact->meter,
            $fact->unit,
            $fact->from,
            $fact->until,
            CommandJournal::now($this->db),
            [
                'id' => $head->id,
                'revision' => (int) $head->revision,
                'digest' => $head->digest,
                'work_ref' => $head->work_ref,
                'attempt_ref' => $head->attempt_ref,
                'snapshot_id' => $head->snapshot_id,
            ],
            [
                'id' => $snapshotId,
                'meter_id' => $snapshot->meter->id,
                'unit' => $snapshot->meter->unit,
                'included_max' => $snapshot->included_max,
                'billable_max' => $snapshot->billable_max,
                'period_ref' => $snapRow->period_ref,
                'commercial_window_id' => $snapshot->commercial_window_id ?? null,
                'original_basis_ref' => $snapRow->original_basis_ref,
                'payer_ref' => isset($snapshot->consent->payer_ref) ? CanonicalJson::encode($snapshot->consent->payer_ref) : null,
                'consent_window_limit' => $snapshot->consent_window_limit ?? ($snapshot->consent->cap_minor ?? null),
                'windows' => array_map(static fn (object $w): array => [
                    'id' => $w->id,
                    'starts_at' => $w->starts_at,
                    'ends_at' => $w->ends_at,
                ], $snapshot->windows),
                'binding_windows' => $bindingIds,
            ],
            $plannerParts,
            $prior,
            $bindingLimits,
            factSnapshotId: $fact->snapshotId,
        );
    }

    /** @param list<string>|null $expected */
    private function reserveAndDispatch(string $school, string $work, string $maximum, ?array $expected = null): ReservationReceipt
    {
        $query = Fixture::query($school);
        $identity = $this->fixture->identity($query, ReserveUsage::ACTION, $work, ReserveUsage::input($query, $this->meter, $maximum));
        $held = $this->app->make(ReserveUsage::class)->reserve($identity, $query, $this->meter, $maximum);
        self::assertSame(CommandResultCode::Succeeded, $held->command->resultCode, $held->reason ?? '');
        if ($expected !== null) {
            self::assertSame($expected, [$held->includedMax, $held->billableMax]);
        }
        $attempt = 'attempt-'.$work;
        $send = $this->fixture->identity(
            $query,
            DispatchReservation::AUTHORIZE,
            'send-'.$work,
            DispatchReservation::input($query, $held->reservationId, $held->stateVersion, $held->fence, $attempt),
        );
        $dispatch = $this->app->make(DispatchReservation::class)->authorizeDispatch(
            $send,
            $query,
            $held->reservationId,
            $held->stateVersion,
            $held->fence,
            $attempt,
        );
        self::assertTrue($dispatch->dispatchAuthorized, $dispatch->reason ?? '');

        return $dispatch;
    }

    /** @param list<SourcePosition> $positions */
    private function fact(
        string $id,
        string $quantity,
        string $work,
        ReservationReceipt $hold,
        int $revision = 1,
        ?string $predecessor = null,
        bool $final = true,
        array $positions = [],
    ): UsageFact {
        return new UsageFact(
            Fixture::ref('source', 'worker'),
            $id,
            $hold->attempt,
            $this->meter,
            'token',
            $quantity,
            $this->factTime,
            $this->factTime->modify('+1 millisecond'),
            Fixture::ref('evidence', $revision === 1 ? 'provider-final' : 'provider-replacement'),
            ['tokens' => $quantity],
            $work,
            $revision,
            $predecessor,
            $hold->snapshotId,
            $final,
            $positions,
        );
    }

    private function settle(string $school, ReservationReceipt $hold, UsageFact $fact, string $key): AllocationResult
    {
        $query = Fixture::query($school);
        $identity = $this->fixture->identity($query, SettleUsage::SETTLE, $key, SettleUsage::settleInput($query, $hold->reservationId, $fact));

        return $this->app->make(SettleUsage::class)->settle($identity, $query, $hold->reservationId, $fact);
    }

    private function correct(
        string $school,
        UsageFact $fact,
        string $key,
        ?string $expectedCorrectionVersion = null,
        ?int $expectedHeadRevision = null,
        ?string $expectedHeadDigest = null,
    ): AllocationResult {
        $query = Fixture::query($school);
        $reason = Fixture::ref('reason', 'supplier-replacement');
        $identity = $this->fixture->identity($query, CorrectUsage::ACTION, $key, CorrectUsage::input($query, $fact, $reason));

        return $this->app->make(CorrectUsage::class)->correct(
            $identity,
            $query,
            $fact,
            $reason,
            $expectedCorrectionVersion,
            $expectedHeadRevision,
            $expectedHeadDigest,
        );
    }

    private function resolve(
        string $key,
        string $allocationId,
        string $expectedDigest,
        ResolutionEvidence $evidence,
    ): ResolutionReceipt {
        $disposition = ResolutionDisposition::PlatformAbsorbed;
        $identity = $this->fixture->identity(
            $evidence->controller,
            ResolveAllocation::ACTION,
            $key,
            ResolveAllocation::input($allocationId, $expectedDigest, $disposition, $evidence),
        );

        return $this->app->make(ResolveAllocation::class)->resolveAllocation(
            $identity,
            $allocationId,
            $expectedDigest,
            $disposition,
            $evidence,
        );
    }

    private function capUsed(string $payer): string
    {
        return (string) $this->db->table('trf_consent_windows')
            ->where('payer_ref', Fixture::ref('payer', $payer)->key())
            ->sole()
            ->used;
    }

    /** @param array<string, mixed> $payload */
    private function proof(string $kind, string $target, string $key, array $payload, int $expected = 0): AdminProof
    {
        $actor = Fixture::ref('actor', 'admin');
        $source = Fixture::ref('source', 'admin');
        $digest = AdminProof::digest($actor, $source, Fixture::SPACE, $kind, $target, $key, $expected, $payload);

        return new AdminProof($actor, $source, Fixture::SPACE, $kind, $target, $key, $digest, $this->periodEnd);
    }

    private function assertSqlState(string $state, callable $write): void
    {
        try {
            $write();
            self::fail("Expected SQLSTATE $state.");
        } catch (Throwable $exception) {
            self::assertTrue(CommandJournal::hasSqlState($exception, $state), $exception->getMessage());
        }
    }

    /**
     * @param  list<string>  $args
     * @return array{0: Process, 1: InputStream}
     */
    private function spawnWorker(array $args): array
    {
        $input = new InputStream;
        $worker = new Process(
            [PHP_BINARY, dirname(__DIR__).'/Concurrency/q07b-resolve-worker.php', ...$args],
            dirname(__DIR__, 4),
            $_ENV + $_SERVER,
        );
        $worker->setInput($input);
        $worker->setTimeout(60);
        $worker->start();
        $this->workers[] = $worker;

        if (! $worker->isRunning() && $worker->getExitCode() !== 0) {
            throw new RuntimeException('Worker failed to start: '.$worker->getErrorOutput());
        }

        return [$worker, $input];
    }
}

final class Q07bAcknowledgements implements DeliveryEvidence
{
    /** @param list<array{string, string}> $positions */
    public function __construct(public array $positions) {}

    public function acknowledged(BillableWindow $window, string $through): DeliveryAcknowledgement
    {
        return new DeliveryAcknowledgement((string) count($this->positions), DeliveryDigest::pairs($this->positions));
    }
}
