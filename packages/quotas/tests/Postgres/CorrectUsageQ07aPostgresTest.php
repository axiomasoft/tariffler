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
use Tariffler\Quotas\Data\AllocationResult;
use Tariffler\Quotas\Data\ReservationReceipt;
use Tariffler\Quotas\Data\UsageFact;
use Tariffler\Quotas\Enums\PoolMode;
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
use Tariffler\Quotas\Usage\SettleUsage;
use Tariffler\Testkit\Barrier;

require_once __DIR__.'/../Concurrency/ReservationHarness.php';

final class CorrectUsageQ07aPostgresTest extends TestCase
{
    private PostgresConnection $db;

    private PostgresConnection $direct;

    private Fixture $fixture;

    private string $schema;

    private string $meter;

    private string $pool;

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
        $this->schema = 'q07a_'.bin2hex(random_bytes(6));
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
                self::assertSame(0, Artisan::call('migrate:reset', ['--database' => 'pgsql', '--force' => true]), Artisan::output());
                $this->db->getSchemaBuilder()->dropIfExists('migrations');
                $this->db->statement("DROP SCHEMA $this->schema");
                DB::purge('pgsql');
            }
        } finally {
            parent::tearDown();
        }
    }

    /**
     * Z5 / E3.3/replace-450 + E5.4/original & E5.4/after-move:
     * - Settle A=800 (800+0) and B=500 (200+300) at M1 -> 1 outbox line L (export_revision=1, qty=300) at M1.
     * - Switch payer for B from M1 to M2.
     * - Correct B from 500 -> 450: new rev2 linked to rev1 at M1, billable 250 (delta -50), M2=0.
     * - Pure CorrectionPlanner movements match persisted trf_movements by canonical key.
     * - Repeat rev2 (same key & new key) -> replayed=true, 0 new revisions/outbox rows.
     * - Mutate body (460) under same key -> IdempotencyConflict; under new key -> conflict; history intact.
     */
    public function test_z5_replace_450_after_payer_switch_to_m2_replay_and_mutated_conflict(): void
    {
        $verify = $this->app->make(VerifyProjections::class);
        [$b, $rev1] = $this->seedZ5Baseline();

        // Verify E5.4/original baseline: 1 outbox line for B at M1 with quantity 300.
        $outbox1 = $this->db->table('trf_outbox')->sole();
        self::assertSame($this->windowM1Id, $outbox1->window_id);
        self::assertSame('1', $outbox1->export_revision);
        self::assertSame('300', $outbox1->quantity);
        $outbox1Payload = CanonicalJson::decodeStoredObject($outbox1->payload);
        self::assertSame('M1', $outbox1Payload->commercial_mapping->billingAccountRef->external_id);
        self::assertSame('token-v1', $outbox1Payload->commercial_mapping->priceRef->external_id);

        // Switch payer for B from M1 to M2 and seal M1 window.
        $this->switchPayerToM2();
        $this->db->table('trf_stream_windows')->where('id', $this->windowM1Id)->update(['status' => 'sealed']);

        // Build pure CorrectionPlanner plan on fixed immutable data BEFORE commit.
        $fact2 = $this->fact('fact-B', '450', 'work-B', $b, 2, $rev1->digest);
        $purePlan = $this->computePureCorrectionPlan($rev1->revisionId, $b->snapshotId, $fact2);
        self::assertTrue($purePlan['ok']);
        self::assertSame('200', $purePlan['included']);
        self::assertSame('250', $purePlan['billable']);
        self::assertSame('-50', $purePlan['billable_delta']);
        self::assertSame('0', $purePlan['restored_included']);
        self::assertNotNull($purePlan['outbox']);
        self::assertFalse($purePlan['outbox']['explicit_zero']);

        // Execute correction rev2 (500 -> 450) with expectedCorrectionVersion guard.
        $rev2 = $this->correct(
            'B',
            $fact2,
            'correct-B-450',
            expectedCorrectionVersion: $purePlan['correction_version'],
            expectedHeadRevision: 1,
            expectedHeadDigest: $rev1->digest,
        );
        self::assertSame(CommandResultCode::Succeeded, $rev2->command->resultCode, $rev2->reason ?? '');
        self::assertSame(['200', '250', '0'], [$rev2->included, $rev2->billable, $rev2->unresolved]);
        self::assertSame('-50', $rev2->billable_delta);
        self::assertSame('250', $rev2->export_quantity);
        self::assertSame(1, $rev2->new_billable_lines);
        self::assertSame('M1', $rev2->payer?->externalId);
        self::assertSame('M1', $rev2->originalBasis?->externalId);
        self::assertSame($b->snapshotId, $rev2->snapshotId);
        self::assertSame('open', $this->db->table('trf_stream_windows')->where('id', $this->windowM1Id)->value('status'));

        // Verify predecessor chain & persisted movement match against pure plan.
        $rev2Row = $this->db->table('trf_usage_revisions')->where('id', $rev2->revisionId)->sole();
        self::assertSame($rev1->revisionId, $rev2Row->predecessor_id);
        self::assertSame($rev1->digest, $rev2Row->predecessor_digest);
        self::assertSame(2, (int) $rev2Row->revision);

        $persistedMovements = $this->db->table('trf_movements')->where('usage_revision_id', $rev2->revisionId)->get()->all();
        $match = CorrectionPlanner::matchMovements($purePlan['movements'], $persistedMovements);
        self::assertTrue($match['matched']);
        self::assertSame(1, $match['persisted_count']);

        // Verify balances: M1 cap used=250, M2 cap used=0, pool/grant used=1000, M1 outbox rev2=250, M2 outbox=0.
        self::assertSame('1000', $this->db->table('trf_pool_balances')->sole()->used);
        self::assertSame('1000', $this->db->table('trf_grants')->sole()->used);
        self::assertSame('250', $this->capUsed('M1'));
        self::assertSame('0', $this->capUsed('M2'));
        self::assertSame(0, $this->db->table('trf_outbox')->where('window_id', $this->windowM2Id)->count());

        $outboxRows = $this->db->table('trf_outbox')->where('window_id', $this->windowM1Id)->orderBy('export_revision')->get()->all();
        self::assertCount(2, $outboxRows);
        self::assertSame(['1', '300'], [$outboxRows[0]->export_revision, $outboxRows[0]->quantity]);
        self::assertSame(['2', '250'], [$outboxRows[1]->export_revision, $outboxRows[1]->quantity]);
        self::assertSame($outboxRows[0]->line_key, $outboxRows[1]->line_key);
        $outbox2Payload = CanonicalJson::decodeStoredObject($outboxRows[1]->payload);
        self::assertSame($outboxRows[0]->digest, $outbox2Payload->predecessor_digest);
        self::assertSame('M1', $outbox2Payload->commercial_mapping->billingAccountRef->external_id);

        // Repeat rev2 with SAME command key -> replayed=true, no new rows.
        $replaySameKey = $this->correct('B', $fact2, 'correct-B-450');
        self::assertTrue($replaySameKey->replayed);
        self::assertSame($rev2->revisionId, $replaySameKey->revisionId);

        // Repeat rev2 with NEW command key -> fact_replay=true, no new rows.
        $replayNewKey = $this->correct('B', $fact2, 'correct-B-450-repeat');
        self::assertTrue($replayNewKey->replayed);
        self::assertSame($rev2->revisionId, $replayNewKey->revisionId);
        self::assertSame(3, $this->db->table('trf_usage_revisions')->count());
        self::assertSame(2, $this->db->table('trf_outbox')->count());

        // Mutate body (460) under SAME command key -> IdempotencyConflict.
        $mutatedFact = $this->fact('fact-B', '460', 'work-B', $b, 2, $rev1->digest);
        $mutatedSameKey = $this->correct('B', $mutatedFact, 'correct-B-450');
        self::assertSame(CommandResultCode::IdempotencyConflict, $mutatedSameKey->command->resultCode);

        // Mutate body (460) under NEW command key -> Rejected(conflict), history untouched.
        $mutatedNewKey = $this->correct('B', $mutatedFact, 'correct-B-460-mutated');
        self::assertSame(CommandResultCode::Rejected, $mutatedNewKey->command->resultCode);
        self::assertSame('conflict', $mutatedNewKey->reason);
        self::assertSame(3, $this->db->table('trf_usage_revisions')->count());
        self::assertSame(2, $this->db->table('trf_outbox')->count());
        self::assertSame('500', $this->db->table('trf_usage_revisions')->where('id', $rev1->revisionId)->value('quantity'));
        self::assertSame('450', $this->db->table('trf_usage_revisions')->where('id', $rev2->revisionId)->value('quantity'));
        self::assertSame([], $verify->verify(Fixture::SPACE));
    }

    /**
     * Z5 / E3.3/replace-150 + E3.4/reverse-to-zero + Проверка возврата:
     * - Independent copy of Z5 baseline (A=800, B=500 as 200+300 at M1), switch payer to M2.
     * - Correct B from 500 -> 150: returns 50 included to M1 pool/grant/binding, billable 0 (delta -300),
     *   publishes explicit zero outbox line (export_revision=2, quantity=0) at M1, M2=0.
     * - Repeat rev2 (same key & new key) -> replayed=true, 0 new outbox rows.
     * - Mutated replay under same key -> IdempotencyConflict; under new key -> conflict; history preserved.
     * - Rollback check: stop corrections, verify ReadUsage::explain() & rev1->rev2 chain & explicit zero preserved.
     */
    public function test_z5_replace_150_returns_50_included_publishes_explicit_zero_and_verifies_rollback(): void
    {
        $verify = $this->app->make(VerifyProjections::class);
        [$b, $rev1] = $this->seedZ5Baseline();
        $this->switchPayerToM2();

        $fact2 = $this->fact('fact-B', '150', 'work-B', $b, 2, $rev1->digest);
        $purePlan = $this->computePureCorrectionPlan($rev1->revisionId, $b->snapshotId, $fact2);
        self::assertTrue($purePlan['ok']);
        self::assertSame('150', $purePlan['included']);
        self::assertSame('0', $purePlan['billable']);
        self::assertSame('-300', $purePlan['billable_delta']);
        self::assertSame('50', $purePlan['restored_included']);
        self::assertTrue($purePlan['outbox']['explicit_zero'] ?? false);

        $rev2 = $this->correct('B', $fact2, 'correct-B-150');
        self::assertSame(CommandResultCode::Succeeded, $rev2->command->resultCode, $rev2->reason ?? '');
        self::assertSame(['150', '0', '0'], [$rev2->included, $rev2->billable, $rev2->unresolved]);
        self::assertSame('-300', $rev2->billable_delta);
        self::assertSame('0', $rev2->export_quantity);
        self::assertSame(1, $rev2->new_billable_lines);
        self::assertSame('M1', $rev2->payer?->externalId);

        // Verify 50 included returned to M1 pool/grant/binding, M1 cap=0, M2 cap=0.
        self::assertSame('950', $this->db->table('trf_pool_balances')->sole()->used);
        self::assertSame('950', $this->db->table('trf_grants')->sole()->used);
        self::assertSame('150', $this->db->table('trf_binding_windows')->where('sublimit_key', 'B')->value('used'));
        self::assertSame('0', $this->capUsed('M1'));
        self::assertSame('0', $this->capUsed('M2'));

        // Verify persisted movements match pure CorrectionPlanner plan (2 movements: -50 included, -300 consent).
        $persistedMovements = $this->db->table('trf_movements')->where('usage_revision_id', $rev2->revisionId)->get()->all();
        $match = CorrectionPlanner::matchMovements($purePlan['movements'], $persistedMovements);
        self::assertTrue($match['matched']);
        self::assertSame(2, $match['persisted_count']);

        // Verify E3.4/reverse-to-zero explicit zero outbox row on same line key L.
        $outboxRows = $this->db->table('trf_outbox')->where('window_id', $this->windowM1Id)->orderBy('export_revision')->get()->all();
        self::assertCount(2, $outboxRows);
        self::assertSame(['1', '300'], [$outboxRows[0]->export_revision, $outboxRows[0]->quantity]);
        self::assertSame(['2', '0'], [$outboxRows[1]->export_revision, $outboxRows[1]->quantity]);
        self::assertSame($outboxRows[0]->line_key, $outboxRows[1]->line_key);
        $outbox2Payload = CanonicalJson::decodeStoredObject($outboxRows[1]->payload);
        self::assertSame($outboxRows[0]->digest, $outbox2Payload->predecessor_digest);
        self::assertSame($rev2->revisionId, $outbox2Payload->usage_revision_id);
        self::assertSame('M1', $outbox2Payload->commercial_mapping->billingAccountRef->external_id);
        self::assertSame(0, $this->db->table('trf_outbox')->where('window_id', $this->windowM2Id)->count());

        // Replay & mutated conflict checks.
        self::assertTrue($this->correct('B', $fact2, 'correct-B-150')->replayed);
        self::assertTrue($this->correct('B', $fact2, 'correct-B-150-repeat')->replayed);
        self::assertSame(2, $this->db->table('trf_outbox')->count());

        $mutated = $this->fact('fact-B', '140', 'work-B', $b, 2, $rev1->digest);
        $mutatedSameKey = $this->correct('B', $mutated, 'correct-B-150');
        self::assertSame(CommandResultCode::IdempotencyConflict, $mutatedSameKey->command->resultCode);
        $mutatedNewKey = $this->correct('B', $mutated, 'correct-B-140-mutated');
        self::assertSame(CommandResultCode::Rejected, $mutatedNewKey->command->resultCode);
        self::assertSame('conflict', $mutatedNewKey->reason);

        // Проверка возврата: stop corrections, verify original fact rev1 & rev2 chain at M1 + explicit zero preserved.
        $read = $this->app->make(ReadUsage::class);
        $explainRev1 = $read->explain($fact2, 1, Fixture::query('B'));
        $explainRev2 = $read->explain($fact2, 2, Fixture::query('B'));
        self::assertFalse($explainRev1['current']);
        self::assertSame('500', $explainRev1['quantity']);
        self::assertTrue($explainRev2['current']);
        self::assertSame('150', $explainRev2['quantity']);
        self::assertSame('0', $this->db->table('trf_outbox')->where('export_revision', '2')->sole()->quantity);
        self::assertSame([], $verify->verify(Fixture::SPACE));
    }

    /**
     * E5.4/unqualified:
     * - Pool 1000, A=800 settled (200 remaining).
     * - B requests 500 without qualified billing route -> rejected before dispatch, 200 remain free.
     * - Attempt to correct unsent B -> rejected predecessor_expected, 0 revisions/movements/outbox for B.
     */
    public function test_e5_4_unqualified_b_is_rejected_before_dispatch_and_has_no_correction(): void
    {
        $verify = $this->app->make(VerifyProjections::class);
        $this->seedFunding('300', '1000');

        // A=800 succeeds (purely included, no overage needed).
        $a = $this->reserveAndDispatch('A', 'work-A', '800');
        $settledA = $this->settle('A', $a, $this->fact('fact-A', '800', 'work-A', $a), 'settle-A');
        self::assertSame(CommandResultCode::Succeeded, $settledA->command->resultCode);
        self::assertSame('800', $this->db->table('trf_pool_balances')->sole()->used);

        // Disable billing route qualification for overage (token_route = false / mismatched route version).
        $this->fixture->routeVersion = 'v-unqualified';

        $queryB = Fixture::query('B');
        $reserveIdentity = $this->fixture->identity($queryB, ReserveUsage::ACTION, 'work-B-unqualified', ReserveUsage::input($queryB, $this->meter, '500'));
        $reserveResult = $this->app->make(ReserveUsage::class)->reserve($reserveIdentity, $queryB, $this->meter, '500');
        self::assertSame(CommandResultCode::Rejected, $reserveResult->command->resultCode);
        self::assertSame('billing_route_unqualified', $reserveResult->reason);

        // Verify 200 remain free, 0 reservations for B, 0 outbox lines.
        self::assertSame('0', $this->db->table('trf_pool_balances')->sole()->held);
        self::assertSame('800', $this->db->table('trf_pool_balances')->sole()->used);
        self::assertSame(1, $this->db->table('trf_reservations')->count()); // only A
        self::assertSame(0, $this->db->table('trf_outbox')->count());

        // Attempt to correct unsent B -> rejected predecessor_expected, no revision/movement/outbox.
        $orphanFact = new UsageFact(
            Fixture::ref('source', 'worker'),
            'fact-B',
            'attempt-work-B',
            $this->meter,
            'token',
            '450',
            $this->factTime,
            $this->factTime->modify('+1 millisecond'),
            Fixture::ref('evidence', 'provider-replacement'),
            ['tokens' => '450'],
            'work-B',
            2,
            str_repeat('a', 64),
            null,
            true,
        );
        $corrResult = $this->correct('B', $orphanFact, 'correct-unsent-B');
        self::assertSame(CommandResultCode::Rejected, $corrResult->command->resultCode);
        self::assertSame('predecessor_expected', $corrResult->reason);
        self::assertSame(1, $this->db->table('trf_usage_revisions')->count()); // only fact-A
        self::assertSame(0, $this->db->table('trf_outbox')->count());
        self::assertSame('800', $this->db->table('trf_pool_balances')->sole()->used);
        self::assertSame([], $verify->verify(Fixture::SPACE));
    }

    /**
     * Transaction crash BEFORE commit (between movement and outbox) + crash AFTER commit + 2-process race:
     * - Trigger on trf_outbox aborts 500->150 before commit -> 0 partial movements/revisions, retry succeeds.
     * - Subprocess crashes after PG19 commit on 500->450 -> parent retry returns replayed=true, 0 duplicates.
     * - Two concurrent PG19 processes race on competing rev2 corrections -> 1 Succeeded, 1 Rejected(conflict).
     */
    public function test_crash_before_commit_crash_after_commit_and_concurrent_race(): void
    {
        $verify = $this->app->make(VerifyProjections::class);
        [$b, $rev1] = $this->seedZ5Baseline();
        $this->switchPayerToM2();

        // 1. Crash BEFORE commit (between trf_movements and trf_outbox) on 500 -> 150.
        $fact150 = $this->fact('fact-B', '150', 'work-B', $b, 2, $rev1->digest);
        $outboxTable = $this->db->getQueryGrammar()->wrapTable('trf_outbox');
        $this->db->statement("CREATE FUNCTION q07a_fail_outbox() RETURNS trigger LANGUAGE plpgsql AS \$\$ BEGIN RAISE EXCEPTION 'q07a abort between movement and outbox' USING ERRCODE = 'P0001'; END \$\$");
        $this->db->statement("CREATE TRIGGER q07a_abort_outbox BEFORE INSERT ON $outboxTable FOR EACH ROW EXECUTE FUNCTION q07a_fail_outbox()");
        try {
            $this->correct('B', $fact150, 'correct-B-crash-before');
            self::fail('Expected PG19 transaction abort before commit.');
        } catch (QueryException $error) {
            self::assertSame('P0001', $error->errorInfo[0]);
        } finally {
            $this->db->statement("DROP TRIGGER q07a_abort_outbox ON $outboxTable");
            $this->db->statement('DROP FUNCTION q07a_fail_outbox()');
        }

        // Verify complete rollback: rev1 untouched, 0 rev2 movements, 1 outbox row (rev1=300), balances unchanged.
        self::assertSame(2, $this->db->table('trf_usage_revisions')->count());
        self::assertSame(1, $this->db->table('trf_outbox')->count());
        self::assertSame(0, $this->db->table('trf_commands')->where('operation_key', 'correct-B-crash-before')->count());
        self::assertSame('1000', $this->db->table('trf_pool_balances')->sole()->used);
        self::assertSame('300', $this->capUsed('M1'));
        self::assertSame([], $verify->verify(Fixture::SPACE));

        // Retry SAME command key after transient crash -> succeeds with explicit zero.
        $rev2 = $this->correct('B', $fact150, 'correct-B-crash-before');
        self::assertSame(CommandResultCode::Succeeded, $rev2->command->resultCode);
        self::assertSame(['150', '0', '0'], [$rev2->included, $rev2->billable, $rev2->unresolved]);
        self::assertSame('0', $this->db->table('trf_outbox')->where('export_revision', '2')->sole()->quantity);
        self::assertSame([], $verify->verify(Fixture::SPACE));

        // 2. Crash AFTER commit (worker commits rev3 150->120, prints 'committed', exits 1 before returning receipt).
        $fromIso = CatalogStore::timestamp($this->factTime);
        $untilIso = CatalogStore::timestamp($this->factTime->modify('+1 millisecond'));
        [$worker, $input] = $this->spawnWorker([
            $this->schema, 'B', 'correct-B-crash-after', $b->snapshotId, $this->meter,
            'work-B', (string) $b->attempt, 'fact-B', '3', (string) $rev2->digest, '120',
            $fromIso, $untilIso, 'crash',
        ]);
        $barrier = new Barrier($worker);
        $barrier->awaitLine('/^\d+$/');
        $input->write("run\n");
        self::assertSame('committed', $barrier->awaitLine('/^committed$/'));
        $input->write("continue\n");
        $input->close();
        $worker->wait();
        self::assertSame(1, $worker->getExitCode());

        // Parent retries SAME command key -> replayed=true, 0 duplicate rows.
        $fact120 = $this->fact('fact-B', '120', 'work-B', $b, 3, $rev2->digest);
        $recovered = $this->correct('B', $fact120, 'correct-B-crash-after');
        self::assertTrue($recovered->replayed);
        self::assertSame(['120', '0', '0'], [$recovered->included, $recovered->billable, $recovered->unresolved]);
        self::assertSame(4, $this->db->table('trf_usage_revisions')->count());
        self::assertSame('920', $this->db->table('trf_pool_balances')->sole()->used);
        self::assertSame([], $verify->verify(Fixture::SPACE));

        // 3. Concurrent race: two PG19 processes race to submit competing rev4 corrections (110 vs 105).
        [$w1, $in1] = $this->spawnWorker([
            $this->schema, 'B', 'correct-B-race-1', $b->snapshotId, $this->meter,
            'work-B', (string) $b->attempt, 'fact-B', '4', (string) $recovered->digest, '110',
            $fromIso, $untilIso, 'none',
        ]);
        [$w2, $in2] = $this->spawnWorker([
            $this->schema, 'B', 'correct-B-race-2', $b->snapshotId, $this->meter,
            'work-B', (string) $b->attempt, 'fact-B', '4', (string) $recovered->digest, '105',
            $fromIso, $untilIso, 'none',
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

        $w1Lines = array_values(array_filter(explode("\n", trim($w1->getOutput()))));
        $w2Lines = array_values(array_filter(explode("\n", trim($w2->getOutput()))));
        /** @var array{code: string, reason: ?string} $r1 */
        $r1 = json_decode((string) end($w1Lines), true, flags: JSON_THROW_ON_ERROR);
        /** @var array{code: string, reason: ?string} $r2 */
        $r2 = json_decode((string) end($w2Lines), true, flags: JSON_THROW_ON_ERROR);
        $codes = [$r1['code'], $r2['code']];
        sort($codes);
        self::assertSame([CommandResultCode::Rejected->value, CommandResultCode::Succeeded->value], $codes);
        $loser = $r1['code'] === CommandResultCode::Rejected->value ? $r1 : $r2;
        self::assertSame('conflict', $loser['reason']);
        self::assertSame(5, $this->db->table('trf_usage_revisions')->count());
        self::assertSame([], $verify->verify(Fixture::SPACE));
    }

    /**
     * Production version_conflict rollback on CorrectUsage + foreign subject rejection:
     * - Stale expectedCorrectionVersion / expectedHeadRevision / expectedHeadDigest -> Rejected(version_conflict),
     *   0 new rows in revisions/allocations/movements/outbox/commands, rev1 untouched.
     * - Foreign subject (A trying to correct B's fact) -> Rejected(fact_unavailable), 0 side effects.
     * - Retry same key with current expectedCorrectionVersion -> Succeeded, 200+250 at M1.
     */
    public function test_version_conflict_on_production_correct_usage_rolls_back_cleanly_and_retry_succeeds(): void
    {
        $verify = $this->app->make(VerifyProjections::class);
        [$b, $rev1] = $this->seedZ5Baseline();
        $this->switchPayerToM2();

        $fact2 = $this->fact('fact-B', '450', 'work-B', $b, 2, $rev1->digest);
        $purePlan = $this->computePureCorrectionPlan($rev1->revisionId, $b->snapshotId, $fact2);
        $staleVersion = str_repeat('0', 64);
        self::assertNotSame($purePlan['correction_version'], $staleVersion);

        // Foreign subject (A) cannot correct B's fact.
        $foreignSubject = $this->correct('A', $fact2, 'correct-B-foreign-subject');
        self::assertSame(CommandResultCode::Rejected, $foreignSubject->command->resultCode);
        self::assertSame('fact_unavailable', $foreignSubject->reason);

        // Stale expectedCorrectionVersion -> Rejected(version_conflict), 0 DB writes.
        $conflict = $this->correct(
            'B',
            $fact2,
            'correct-B-versioned',
            expectedCorrectionVersion: $staleVersion,
            expectedHeadRevision: 1,
            expectedHeadDigest: $rev1->digest,
        );
        self::assertSame(CommandResultCode::Rejected, $conflict->command->resultCode);
        self::assertSame('version_conflict', $conflict->reason);
        self::assertSame(2, $this->db->table('trf_usage_revisions')->count());
        self::assertSame(1, $this->db->table('trf_outbox')->count());
        self::assertSame(0, $this->db->table('trf_commands')->where('operation_key', 'correct-B-versioned')->count());
        self::assertSame('300', $this->capUsed('M1'));
        self::assertSame([], $verify->verify(Fixture::SPACE));

        // Retry SAME command key with current expectedCorrectionVersion -> Succeeded.
        $succeeded = $this->correct(
            'B',
            $fact2,
            'correct-B-versioned',
            expectedCorrectionVersion: $purePlan['correction_version'],
            expectedHeadRevision: 1,
            expectedHeadDigest: $rev1->digest,
        );
        self::assertSame(CommandResultCode::Succeeded, $succeeded->command->resultCode, $succeeded->reason ?? '');
        self::assertSame(['200', '250', '0'], [$succeeded->included, $succeeded->billable, $succeeded->unresolved]);
        self::assertSame('250', $this->capUsed('M1'));
        self::assertSame('0', $this->capUsed('M2'));
        self::assertSame([], $verify->verify(Fixture::SPACE));
    }

    /** @return array{0: ReservationReceipt, 1: AllocationResult} */
    private function seedZ5Baseline(): array
    {
        $this->seedFunding('300', '1000');
        $a = $this->reserveAndDispatch('A', 'work-A', '800');
        $b = $this->reserveAndDispatch('B', 'work-B', '500', ['200', '300']);

        $settledA = $this->settle('A', $a, $this->fact('fact-A', '800', 'work-A', $a), 'settle-A');
        self::assertSame(CommandResultCode::Succeeded, $settledA->command->resultCode);
        self::assertSame(['800', '0', '0'], [$settledA->included, $settledA->billable, $settledA->unresolved]);

        $rev1 = $this->settle('B', $b, $this->fact('fact-B', '500', 'work-B', $b), 'settle-B');
        self::assertSame(CommandResultCode::Succeeded, $rev1->command->resultCode);
        self::assertSame(['200', '300', '0'], [$rev1->included, $rev1->billable, $rev1->unresolved]);
        self::assertSame('M1', $rev1->payer?->externalId);

        return [$b, $rev1];
    }

    private function seedFunding(string $cap, string $grantMinor): void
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
        $poolArgs = [$owner, $this->meter, PoolMode::FiniteGrants, $this->calendar];
        $poolReceipt = $funding->registerPool(
            $this->proof(ConfigureFunding::REGISTER_POOL, 'pool-M1', 'pool-M1', ConfigureFunding::poolInput(...$poolArgs)),
            ...$poolArgs,
        );
        self::assertSame(CommandResultCode::Succeeded, $poolReceipt->resultCode);
        $this->pool = (string) $poolReceipt->resultRef;

        $grantArgs = ['lot-1', $owner, '1', $grantMinor, $this->periodStart, $this->periodEnd, Fixture::ref('evidence', 'lot-1')];
        $grantReceipt = $this->app->make(GrantLedger::class)->issueGrant(
            $this->proof(GrantLedger::ISSUE_GRANT, $this->pool, 'grant-1', GrantLedger::issueInput(...$grantArgs)),
            ...$grantArgs,
        );
        self::assertSame(CommandResultCode::Succeeded, $grantReceipt->resultCode);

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
        $this->db->table('trf_stream_windows')->insert([
            'space_id' => Fixture::SPACE,
            'id' => $this->windowM1Id,
            'export_partition' => 'M1',
            'period_ref' => 'period-1',
            'starts_at' => CatalogStore::timestamp($this->periodStart),
            'ends_at' => CatalogStore::timestamp($this->periodEnd),
            'status' => 'open',
            'basis_refs' => CanonicalJson::encode([$basisM1]),
        ]);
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

    private function fact(
        string $id,
        string $quantity,
        string $work,
        ReservationReceipt $hold,
        int $revision = 1,
        ?string $predecessor = null,
        bool $final = true,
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

    /**
     * @param  list<string>  $args
     * @return array{0: Process, 1: InputStream}
     */
    private function spawnWorker(array $args): array
    {
        $input = new InputStream;
        $worker = new Process(
            [PHP_BINARY, dirname(__DIR__).'/Concurrency/q07a-correct-worker.php', ...$args],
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
