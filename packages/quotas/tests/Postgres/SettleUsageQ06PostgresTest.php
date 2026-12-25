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
use Tariffler\Core\Catalog\AssignPlan;
use Tariffler\Core\Catalog\BuiltinFeatureEvaluator;
use Tariffler\Core\Catalog\PublishPlanVersion;
use Tariffler\Core\Data\AccessQuery;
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
use Tariffler\Quotas\Enums\ReservationState;
use Tariffler\Quotas\Funding\ConfigureFunding;
use Tariffler\Quotas\Funding\FundingCalendar;
use Tariffler\Quotas\Funding\GrantLedger;
use Tariffler\Quotas\QuotasServiceProvider;
use Tariffler\Quotas\Storage\VerifyProjections;
use Tariffler\Quotas\Tests\Concurrency\ReservationHarness as Fixture;
use Tariffler\Quotas\Usage\CorrectUsage;
use Tariffler\Quotas\Usage\DispatchReservation;
use Tariffler\Quotas\Usage\ReadUsage;
use Tariffler\Quotas\Usage\ReserveUsage;
use Tariffler\Quotas\Usage\SettlePlanner;
use Tariffler\Quotas\Usage\SettleUsage;
use Tariffler\Testkit\Barrier;

require_once __DIR__.'/../Concurrency/ReservationHarness.php';

final class SettleUsageQ06PostgresTest extends TestCase
{
    private PostgresConnection $db;

    private PostgresConnection $direct;

    private Fixture $fixture;

    private string $schema;

    private string $meter;

    private string $pool;

    private string $window1Id;

    private string $window2Id;

    private FundingCalendar $calendar;

    private DateTimeImmutable $period1Start;

    private DateTimeImmutable $periodBoundary;

    private DateTimeImmutable $period2End;

    private DateTimeImmutable $factTimeInPeriod1;

    /** @var list<Process> */
    private array $workers = [];

    protected function getPackageProviders($app): array
    {
        return [PluginsServiceProvider::class, TarifflerServiceProvider::class, QuotasServiceProvider::class];
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->schema = 'q06_'.bin2hex(random_bytes(6));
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
     * Z4 in the next period (period-2 after period-1 ended):
     * - intermediate non-final reading before final 450 produces no terminal settlement
     * - foreign attempt, next-window timestamp, and wrong subject are rejected without side effects
     * - abort between movement and outbox rolls back both parts atomically
     * - repeat of original command settles 200 included + 250 billable in period-1, releases 50 once, 0 effect in period-2
     * - pure SettlePlanner movements match persisted trf_movements by canonical key
     * - replay (same key & new key same fact) returns original result; extra attempt on released 50 is rejected stale
     * - rollback check via ReadUsage::explain + separate CorrectUsage rev 2
     */
    public function test_z4_next_period_intermediate_foreign_attempt_abort_between_movement_and_outbox_then_final_450_and_replay(): void
    {
        $this->seedTwoPeriodFunding('300', '1000');
        $verify = $this->app->make(VerifyProjections::class);

        // In period-1: A consumes 800 included; B reserves max 500 (200 included + 300 billable) and dispatches.
        $a = $this->reserveAndDispatch('A', 'work-A', '800', $this->factTimeInPeriod1);
        $factA = $this->fact('fact-A', '800', 'work-A', $a, $this->factTimeInPeriod1);
        $settledA = $this->settle('A', $a, $factA, 'settle-A');
        self::assertSame(CommandResultCode::Succeeded, $settledA->command->resultCode);
        self::assertSame(['800', '0', '0'], [$settledA->included, $settledA->billable, $settledA->unresolved]);

        $b = $this->reserveAndDispatch('B', 'work-B', '500', $this->factTimeInPeriod1, ['200', '300']);
        self::assertSame('period-1', $this->db->table('trf_decision_snapshots')->where('id', $b->snapshotId)->value('period_ref'));

        // Cross the real PostgreSQL clock boundary from period-1 into period-2.
        $this->awaitNextPeriod();
        self::assertGreaterThan($this->periodBoundary, CommandJournal::now($this->db));

        // 1. Intermediate non-final reading before final 450 -> no terminal settlement, hold preserved.
        $nonFinal = $this->fact('fact-B', '300', 'work-B', $b, $this->factTimeInPeriod1, final: false);
        $nonFinalReceipt = $this->settle('B', $b, $nonFinal, 'settle-B');
        self::assertSame(CommandResultCode::Rejected, $nonFinalReceipt->command->resultCode);
        self::assertSame('fact_not_final', $nonFinalReceipt->reason);
        self::assertSame('dispatching', $this->db->table('trf_reservations')->where('id', $b->reservationId)->value('state'));
        self::assertSame(1, $this->db->table('trf_usage_revisions')->count()); // only fact-A
        self::assertSame(0, $this->db->table('trf_outbox')->count());
        self::assertSame('200', $this->db->table('trf_pool_balances')->sole()->held);
        self::assertSame('300', $this->db->table('trf_consent_windows')->sole()->held);

        // 2. Foreign attempt ID -> rejected conflict, no side effects.
        $foreignAttempt = new UsageFact(
            Fixture::ref('source', 'worker'),
            'fact-B',
            'attempt-foreign',
            $this->meter,
            'token',
            '450',
            $this->factTimeInPeriod1,
            $this->factTimeInPeriod1->modify('+1 millisecond'),
            Fixture::ref('evidence', 'provider-final'),
            ['tokens' => '450'],
            'work-B',
            1,
            null,
            $b->snapshotId,
            true,
        );
        $foreignReceipt = $this->settle('B', $b, $foreignAttempt, 'settle-B-foreign-attempt');
        self::assertSame(CommandResultCode::Rejected, $foreignReceipt->command->resultCode);
        self::assertSame('conflict', $foreignReceipt->reason);

        // 3. Fact timestamped in next period (period-2) against period-1 reservation -> rejected conflict.
        $inPeriod2 = $this->fact('fact-B', '450', 'work-B', $b, CommandJournal::now($this->db));
        $nextPeriodReceipt = $this->settle('B', $b, $inPeriod2, 'settle-B-period2');
        self::assertSame(CommandResultCode::Rejected, $nextPeriodReceipt->command->resultCode);
        self::assertSame('conflict', $nextPeriodReceipt->reason);

        // 4. Wrong subject (A trying to settle B's reservation) -> reservation_unavailable.
        $finalFactB = $this->fact('fact-B', '450', 'work-B', $b, $this->factTimeInPeriod1);
        $wrongSubject = $this->settle('A', $b, $finalFactB, 'settle-B-wrong-subject');
        self::assertSame(CommandResultCode::Rejected, $wrongSubject->command->resultCode);
        self::assertSame('reservation_unavailable', $wrongSubject->reason);

        self::assertSame(1, $this->db->table('trf_usage_revisions')->count());
        self::assertSame(0, $this->db->table('trf_outbox')->count());
        self::assertSame('200', $this->db->table('trf_pool_balances')->sole()->held);
        self::assertSame('300', $this->db->table('trf_consent_windows')->sole()->held);

        // 5. Abort BETWEEN movement and outbox using a PG19 BEFORE INSERT trigger on trf_outbox.
        $outboxTable = $this->db->getQueryGrammar()->wrapTable('trf_outbox');
        $this->db->statement("CREATE FUNCTION q06_fail_outbox() RETURNS trigger LANGUAGE plpgsql AS \$\$ BEGIN RAISE EXCEPTION 'abort between movement and outbox' USING ERRCODE = 'P0001'; END \$\$");
        $this->db->statement("CREATE TRIGGER q06_abort_outbox BEFORE INSERT ON $outboxTable FOR EACH ROW EXECUTE FUNCTION q06_fail_outbox()");
        try {
            $this->settle('B', $b, $finalFactB, 'settle-B');
            self::fail('Expected PG19 transaction abort between movement and outbox.');
        } catch (QueryException $error) {
            self::assertSame('P0001', $error->errorInfo[0]);
            self::assertStringContainsString('abort between movement and outbox', $error->getMessage());
        } finally {
            $this->db->statement("DROP TRIGGER q06_abort_outbox ON $outboxTable");
            $this->db->statement('DROP FUNCTION q06_fail_outbox()');
        }

        // Verify full rollback: no movements without outbox, no revision, no command receipt, reservation still dispatching.
        self::assertSame('dispatching', $this->db->table('trf_reservations')->where('id', $b->reservationId)->value('state'));
        self::assertSame(2, (int) $this->db->table('trf_reservations')->where('id', $b->reservationId)->value('state_version'));
        self::assertSame(1, $this->db->table('trf_usage_revisions')->count());
        self::assertSame(0, $this->db->table('trf_outbox')->count());
        self::assertSame(0, $this->db->table('trf_outbox_sequences')->count());
        self::assertSame(0, $this->db->table('trf_commands')->where('operation_key', 'settle-B')->count());
        self::assertSame('200', $this->db->table('trf_pool_balances')->sole()->held);
        self::assertSame('800', $this->db->table('trf_pool_balances')->sole()->used);
        self::assertSame('300', $this->db->table('trf_consent_windows')->sole()->held);
        self::assertSame('0', $this->db->table('trf_consent_windows')->sole()->used);
        self::assertSame([], $verify->verify(Fixture::SPACE));

        // 6. Compute pure SettlePlanner plan on fixed immutable data BEFORE commit.
        $resRow = $this->db->table('trf_reservations')->where('id', $b->reservationId)->sole();
        $snapRow = $this->db->table('trf_decision_snapshots')->where('id', $b->snapshotId)->sole();
        $snapObj = CanonicalJson::decodeStoredObject($snapRow->body);
        $partsB = $this->db->table('trf_reservation_parts')->where('reservation_id', $b->reservationId)->orderBy('ordinal')->get()->all();
        $expectedVersion = SettlePlanner::settlementVersion(
            $resRow->id,
            $resRow->state,
            (int) $resRow->state_version,
            (int) $resRow->fence,
            $resRow->dispatch_attempt,
            $resRow->snapshot_id,
            $partsB,
        );
        $purePlan = SettlePlanner::plan(
            '450',
            true,
            'work-B',
            $b->attempt,
            $this->meter,
            'token',
            $finalFactB->from,
            $finalFactB->until,
            CommandJournal::now($this->db),
            [
                'id' => $resRow->id,
                'work_ref' => $resRow->work_ref,
                'state' => $resRow->state,
                'state_version' => (int) $resRow->state_version,
                'fence' => (int) $resRow->fence,
                'dispatch_attempt' => $resRow->dispatch_attempt,
                'snapshot_id' => $resRow->snapshot_id,
            ],
            [
                'id' => $snapObj->id,
                'meter_id' => $snapObj->meter->id,
                'unit' => $snapObj->meter->unit,
                'included_max' => $snapObj->included_max,
                'billable_max' => $snapObj->billable_max,
                'period_ref' => $snapObj->period_ref,
                'commercial_window_id' => $snapObj->commercial_window_id,
                'windows' => array_map(static fn (object $w): array => [
                    'id' => $w->id,
                    'starts_at' => $w->starts_at,
                    'ends_at' => $w->ends_at,
                    'period_ref' => $w->period_ref,
                ], $snapObj->windows),
                'binding_windows' => $snapObj->binding_windows ?? [],
            ],
            $partsB,
            expectedSettlementVersion: $expectedVersion,
            expectedStateVersion: 2,
            expectedFence: 2,
        );
        self::assertTrue($purePlan['ok']);
        self::assertSame('200', $purePlan['included']);
        self::assertSame('250', $purePlan['billable']);
        self::assertSame('50', $purePlan['released_billable']);
        self::assertSame('50', $purePlan['released_total']);

        // 7. Repeat original command 'settle-B' -> commits atomically in period-1!
        $settled = $this->settle('B', $b, $finalFactB, 'settle-B');
        self::assertSame(CommandResultCode::Succeeded, $settled->command->resultCode, $settled->reason ?? '');
        self::assertFalse($settled->replayed);
        self::assertSame('200', $settled->included);
        self::assertSame('250', $settled->billable);
        self::assertSame('0', $settled->unresolved);
        self::assertSame('250', $settled->export_quantity);
        self::assertSame(1, $settled->new_billable_lines);
        self::assertSame('period-1', $settled->periodRef);
        self::assertSame('M1', $settled->payer?->externalId);

        // Verify reservation, balances, consent (50 freed once), and outbox (only in period-1, 0 in period-2).
        self::assertSame('settled', $this->db->table('trf_reservations')->where('id', $b->reservationId)->value('state'));
        self::assertSame(3, (int) $this->db->table('trf_reservations')->where('id', $b->reservationId)->value('state_version'));
        self::assertSame('0', $this->db->table('trf_pool_balances')->sole()->held);
        self::assertSame('1000', $this->db->table('trf_pool_balances')->sole()->used);
        self::assertSame('0', $this->db->table('trf_grants')->sole()->held);
        self::assertSame('1000', $this->db->table('trf_grants')->sole()->used);
        self::assertSame('0', $this->db->table('trf_binding_windows')->where('sublimit_key', 'B')->value('held'));
        self::assertSame('200', $this->db->table('trf_binding_windows')->where('sublimit_key', 'B')->value('used'));
        self::assertSame('0', $this->db->table('trf_consent_windows')->sole()->held);
        self::assertSame('250', $this->db->table('trf_consent_windows')->sole()->used);

        $outboxRows = $this->db->table('trf_outbox')->get()->all();
        self::assertCount(1, $outboxRows);
        self::assertSame($this->window1Id, $outboxRows[0]->window_id);
        self::assertSame('250', $outboxRows[0]->quantity);
        self::assertSame('1', $outboxRows[0]->out_seq);
        self::assertSame('1', $outboxRows[0]->export_revision);
        self::assertSame($settled->revisionId, $outboxRows[0]->usage_revision_id);
        self::assertSame(0, $this->db->table('trf_outbox')->where('window_id', $this->window2Id)->count());
        self::assertSame(0, $this->db->table('trf_outbox_sequences')->where('window_id', $this->window2Id)->count());

        // Match pure SettlePlanner movements against persisted trf_movements for B's revision.
        $persistedSettleMoves = $this->db->table('trf_movements')->where('usage_revision_id', $settled->revisionId)->get()->all();
        $match = SettlePlanner::matchMovements($purePlan['movements'], $persistedSettleMoves);
        self::assertTrue($match['matched'], json_encode($match, JSON_THROW_ON_ERROR));

        // 8. Replays and protection against double-charging the released 50.
        $replaySameKey = $this->settle('B', $b, $finalFactB, 'settle-B');
        self::assertTrue($replaySameKey->replayed);
        self::assertSame($settled->revisionId, $replaySameKey->revisionId);
        self::assertSame('period-1', $replaySameKey->periodRef);
        self::assertSame('250', $replaySameKey->billable);

        $replayNewKey = $this->settle('B', $b, $finalFactB, 'settle-B-retry-key');
        self::assertTrue($replayNewKey->replayed);
        self::assertSame($settled->revisionId, $replayNewKey->revisionId);

        $chargeFreed50 = $this->settle('B', $b, $this->fact('fact-B-extra-50', '50', 'work-B', $b, $this->factTimeInPeriod1), 'settle-B-extra-50');
        self::assertSame(CommandResultCode::Rejected, $chargeFreed50->command->resultCode);
        self::assertSame('stale', $chargeFreed50->reason);

        $tamperSameFact = $this->settle('B', $b, $this->fact('fact-B', '500', 'work-B', $b, $this->factTimeInPeriod1), 'settle-B-tamper');
        self::assertSame(CommandResultCode::Rejected, $tamperSameFact->command->resultCode);
        self::assertSame('conflict', $tamperSameFact->reason);

        self::assertSame(2, $this->db->table('trf_usage_revisions')->count());
        self::assertSame(1, $this->db->table('trf_outbox')->count());
        self::assertSame('250', $this->db->table('trf_consent_windows')->sole()->used);
        self::assertSame([], $verify->verify(Fixture::SPACE));

        // 9. Rollback check: inspect original receipt/movements/outbox and verify accepted result is adjusted only via separate revision.
        $explained = $this->app->make(ReadUsage::class)->explain($finalFactB, 1, Fixture::query('B'));
        self::assertTrue($explained['current']);
        self::assertSame('period-1', $explained['period_ref']);
        self::assertSame('200', $explained['included']);
        self::assertSame('250', $explained['billable']);

        $correctionFact = $this->fact('fact-B', '420', 'work-B', $b, $this->factTimeInPeriod1, revision: 2, predecessor: $settled->digest);
        $reason = Fixture::ref('reason', 'post-settlement-adjustment');
        $queryB = Fixture::query('B');
        $corrIdentity = $this->fixture->identity($queryB, CorrectUsage::ACTION, 'correct-B-rev2', CorrectUsage::input($queryB, $correctionFact, $reason));
        $corrected = $this->app->make(CorrectUsage::class)->correct($corrIdentity, $queryB, $correctionFact, $reason);
        self::assertSame(CommandResultCode::Succeeded, $corrected->command->resultCode);
        self::assertSame(['200', '220', '0'], [$corrected->included, $corrected->billable, $corrected->unresolved]);
        self::assertSame('period-1', $corrected->periodRef);
        self::assertSame(0, $this->db->table('trf_outbox')->where('window_id', $this->window2Id)->count());
        self::assertSame([], $verify->verify(Fixture::SPACE));
    }

    /**
     * Z4 abort AFTER commit (separate OS process crashes after commit before replying):
     * - caller repeats original command with same key -> recovers same receipt in period-1 without duplicate effects
     * - same key with different quantity -> IdempotencyConflict
     */
    public function test_z4_lost_response_after_commit_recovers_original_receipt_without_duplicate_effects(): void
    {
        $this->seedTwoPeriodFunding('300', '1000');
        $verify = $this->app->make(VerifyProjections::class);

        $a = $this->reserveAndDispatch('A', 'work-A', '800', $this->factTimeInPeriod1);
        $this->settle('A', $a, $this->fact('fact-A', '800', 'work-A', $a, $this->factTimeInPeriod1), 'settle-A');
        $b = $this->reserveAndDispatch('B', 'work-B', '500', $this->factTimeInPeriod1, ['200', '300']);
        $this->awaitNextPeriod();

        $fromIso = CatalogStore::timestamp($this->factTimeInPeriod1);
        $untilIso = CatalogStore::timestamp($this->factTimeInPeriod1->modify('+1 millisecond'));

        [$worker, $in] = $this->worker('B', 'settle-B-crash', $b, 'fact-B', '450', $fromIso, $untilIso, 'crash');
        $in->write("run\n");
        (new Barrier($worker))->awaitLine('/^committed$/');
        $worker->stop(0);

        // Repeat exact original command after lost response.
        $finalFactB = $this->fact('fact-B', '450', 'work-B', $b, $this->factTimeInPeriod1);
        $recovered = $this->settle('B', $b, $finalFactB, 'settle-B-crash');
        self::assertSame(CommandResultCode::Succeeded, $recovered->command->resultCode);
        self::assertTrue($recovered->replayed);
        self::assertSame('200', $recovered->included);
        self::assertSame('250', $recovered->billable);
        self::assertSame('period-1', $recovered->periodRef);
        self::assertSame('250', $recovered->export_quantity);
        self::assertSame(1, $recovered->new_billable_lines);

        // Same key with mutated payload -> IdempotencyConflict.
        $mutated = $this->settle('B', $b, $this->fact('fact-B', '460', 'work-B', $b, $this->factTimeInPeriod1), 'settle-B-crash');
        self::assertSame(CommandResultCode::IdempotencyConflict, $mutated->command->resultCode);

        // Exactly 1 revision for fact-B, 1 outbox row in period-1, 0 in period-2, 50 released once.
        self::assertSame(1, $this->db->table('trf_usage_revisions')->where('fact_id', 'fact-B')->count());
        self::assertSame(1, $this->db->table('trf_outbox')->where('window_id', $this->window1Id)->count());
        self::assertSame(0, $this->db->table('trf_outbox')->where('window_id', $this->window2Id)->count());
        self::assertSame('250', $this->db->table('trf_consent_windows')->sole()->used);
        self::assertSame('0', $this->db->table('trf_consent_windows')->sole()->held);
        self::assertSame([], $verify->verify(Fixture::SPACE));
    }

    /**
     * Concurrent settlement race between two live PG19 processes on the same reservation:
     * exactly one succeeds (200 + 250 in period-1), the loser is rejected stale, no double effect.
     */
    public function test_concurrent_settle_race_between_two_pg19_processes_commits_once(): void
    {
        $this->seedTwoPeriodFunding('300', '1000');
        $verify = $this->app->make(VerifyProjections::class);

        $a = $this->reserveAndDispatch('A', 'work-A', '800', $this->factTimeInPeriod1);
        $this->settle('A', $a, $this->fact('fact-A', '800', 'work-A', $a, $this->factTimeInPeriod1), 'settle-A');
        $b = $this->reserveAndDispatch('B', 'work-B', '500', $this->factTimeInPeriod1, ['200', '300']);
        $this->awaitNextPeriod();

        $fromIso = CatalogStore::timestamp($this->factTimeInPeriod1);
        $untilIso = CatalogStore::timestamp($this->factTimeInPeriod1->modify('+1 millisecond'));

        // Hold exclusive lock on period-1 stream window so both workers block on the exact same PG19 row lock.
        $this->db->beginTransaction();
        $this->db->table('trf_stream_windows')->where('id', $this->window1Id)->lock('for no key update')->sole();

        [$w1, $in1, $pid1] = $this->worker('B', 'settle-race-1', $b, 'fact-race-1', '450', $fromIso, $untilIso, 'none');
        [$w2, $in2, $pid2] = $this->worker('B', 'settle-race-2', $b, 'fact-race-2', '450', $fromIso, $untilIso, 'none');
        self::assertNotSame($pid1, $pid2);

        $in1->write("run\n");
        $in2->write("run\n");
        $this->waitForLock([$w1, $w2], [$pid1, $pid2]);
        $this->db->rollBack();

        $r1 = $this->workerResult($w1);
        $r2 = $this->workerResult($w2);

        $codes = [$r1['code'], $r2['code']];
        sort($codes);
        self::assertSame([CommandResultCode::Rejected->value, CommandResultCode::Succeeded->value], $codes);

        $winner = $r1['code'] === CommandResultCode::Succeeded->value ? $r1 : $r2;
        $loser = $r1['code'] === CommandResultCode::Rejected->value ? $r1 : $r2;

        self::assertSame('200', $winner['included']);
        self::assertSame('250', $winner['billable']);
        self::assertSame('period-1', $winner['period_ref']);
        self::assertSame('stale', $loser['reason']);

        self::assertSame(2, $this->db->table('trf_usage_revisions')->count()); // fact-A + 1 winner
        self::assertSame(1, $this->db->table('trf_outbox')->where('window_id', $this->window1Id)->count());
        self::assertSame(0, $this->db->table('trf_outbox')->where('window_id', $this->window2Id)->count());
        self::assertSame('250', $this->db->table('trf_consent_windows')->sole()->used);
        self::assertSame('0', $this->db->table('trf_consent_windows')->sole()->held);
        self::assertSame([], $verify->verify(Fixture::SPACE));
    }

    /**
     * Settlement from pending_reconciliation in the next period + split-phase host transaction rollback.
     */
    public function test_settle_from_pending_reconciliation_and_split_phase_host_rollback(): void
    {
        $this->seedTwoPeriodFunding('300', '1000');
        $verify = $this->app->make(VerifyProjections::class);

        $a = $this->reserveAndDispatch('A', 'work-A', '800', $this->factTimeInPeriod1);
        $this->settle('A', $a, $this->fact('fact-A', '800', 'work-A', $a, $this->factTimeInPeriod1), 'settle-A');
        $b = $this->reserveAndDispatch('B', 'work-B', '500', $this->factTimeInPeriod1, ['200', '300']);
        $this->awaitNextPeriod();

        // Escalate B to pending_reconciliation after lease expiry.
        $this->db->table('trf_reservations')->where('id', $b->reservationId)->update([
            'lease_until' => CatalogStore::timestamp(CommandJournal::now($this->db)->modify('-1 second')),
        ]);
        $escalated = $this->app->make(DispatchReservation::class)->escalateExpiredDispatch(
            Fixture::SPACE,
            $b->reservationId,
            $b->stateVersion,
            $b->fence,
            ReservationState::Dispatching,
        );
        self::assertSame(ReservationState::PendingReconciliation, $escalated->state);

        // Split-phase settle inside a host transaction that aborts before commit -> 0 persisted effects.
        $queryB = Fixture::query('B');
        $factB = $this->fact('fact-B-pr', '450', 'work-B', $b, $this->factTimeInPeriod1);
        $identity = $this->fixture->identity($queryB, SettleUsage::SETTLE, 'settle-B-split', SettleUsage::settleInput($queryB, $b->reservationId, $factB));
        $service = $this->app->make(SettleUsage::class);
        $prepared = $service->prepareSettle($identity, $queryB, $b->reservationId, $factB);

        try {
            $this->db->transaction(function () use ($service, $prepared): void {
                $inTx = $service->executePreparedSettle($this->db, $prepared);
                self::assertSame(CommandResultCode::Succeeded, $inTx->command->resultCode);
                throw new RuntimeException('host transaction rolled back after executePreparedSettle');
            });
            self::fail('Expected host rollback exception.');
        } catch (RuntimeException $error) {
            self::assertSame('host transaction rolled back after executePreparedSettle', $error->getMessage());
        }

        self::assertSame('pending_reconciliation', $this->db->table('trf_reservations')->where('id', $b->reservationId)->value('state'));
        self::assertSame(0, $this->db->table('trf_usage_revisions')->where('fact_id', 'fact-B-pr')->count());
        self::assertSame(0, $this->db->table('trf_outbox')->count());
        self::assertSame('300', $this->db->table('trf_consent_windows')->sole()->held);

        // Retry after rollback -> commits cleanly from pending_reconciliation in period-1.
        $prepared2 = $service->prepareSettle($identity, $queryB, $b->reservationId, $factB);
        $committed = $this->db->transaction(fn (): AllocationResult => $service->executePreparedSettle($this->db, $prepared2));
        self::assertSame(CommandResultCode::Succeeded, $committed->command->resultCode);
        self::assertSame(['200', '250', '0'], [$committed->included, $committed->billable, $committed->unresolved]);
        self::assertSame('period-1', $committed->periodRef);
        self::assertSame('settled', $this->db->table('trf_reservations')->where('id', $b->reservationId)->value('state'));
        self::assertSame(1, $this->db->table('trf_outbox')->where('window_id', $this->window1Id)->count());
        self::assertSame(0, $this->db->table('trf_outbox')->where('window_id', $this->window2Id)->count());
        self::assertSame('250', $this->db->table('trf_consent_windows')->sole()->used);
        self::assertSame('0', $this->db->table('trf_consent_windows')->sole()->held);
        self::assertSame([], $verify->verify(Fixture::SPACE));
    }

    /**
     * Q06-B1: Production SettleUsage enforces SettlePlanner::plan() version-conflict guard on PG19:
     * - reservation transitions dispatching (v2, fence 2) -> pending_reconciliation (v3, fence 3)
     * - SettleUsage::settle with stale expectedSettlementVersion / expectedStateVersion / expectedFence
     *   returns Rejected('version_conflict'), writes 0 revisions/movements/outbox/commands, and preserves VerifyProjections=[]
     * - retry with current settlementVersion commits 200+250 in period-1 cleanly with VerifyProjections=[]
     */
    public function test_version_conflict_on_production_settle_usage_rolls_back_cleanly_and_retry_with_current_version_succeeds(): void
    {
        $this->seedTwoPeriodFunding('300', '1000');
        $verify = $this->app->make(VerifyProjections::class);

        $a = $this->reserveAndDispatch('A', 'work-A', '800', $this->factTimeInPeriod1);
        $this->settle('A', $a, $this->fact('fact-A', '800', 'work-A', $a, $this->factTimeInPeriod1), 'settle-A');
        $b = $this->reserveAndDispatch('B', 'work-B', '500', $this->factTimeInPeriod1, ['200', '300']);
        $this->awaitNextPeriod();

        $partsB = $this->db->table('trf_reservation_parts')->where('reservation_id', $b->reservationId)->orderBy('ordinal')->get()->all();
        $staleRow = $this->db->table('trf_reservations')->where('id', $b->reservationId)->sole();
        $staleVersion = SettlePlanner::settlementVersion(
            $staleRow->id,
            $staleRow->state,
            (int) $staleRow->state_version,
            (int) $staleRow->fence,
            $staleRow->dispatch_attempt,
            $staleRow->snapshot_id,
            $partsB,
        );
        self::assertSame(2, (int) $staleRow->state_version);
        self::assertSame(2, (int) $staleRow->fence);

        // Escalate B to pending_reconciliation (v3, fence 3) so the previously read version becomes stale.
        $this->db->table('trf_reservations')->where('id', $b->reservationId)->update([
            'lease_until' => CatalogStore::timestamp(CommandJournal::now($this->db)->modify('-1 second')),
        ]);
        $escalated = $this->app->make(DispatchReservation::class)->escalateExpiredDispatch(
            Fixture::SPACE,
            $b->reservationId,
            $b->stateVersion,
            $b->fence,
            ReservationState::Dispatching,
        );
        self::assertSame(ReservationState::PendingReconciliation, $escalated->state);
        self::assertSame(3, $escalated->stateVersion);
        self::assertSame(3, $escalated->fence);

        $factB = $this->fact('fact-B-vc', '450', 'work-B', $b, $this->factTimeInPeriod1);
        $movementsBefore = $this->db->table('trf_movements')->count();

        // 1. Stale expectedSettlementVersion -> Rejected('version_conflict'), full rollback (0 partial writes, 0 command row).
        $vcDigest = $this->settle('B', $b, $factB, 'settle-B-versioned', expectedSettlementVersion: $staleVersion);
        self::assertSame(CommandResultCode::Rejected, $vcDigest->command->resultCode);
        self::assertSame('version_conflict', $vcDigest->reason);
        self::assertSame(1, $this->db->table('trf_usage_revisions')->count());
        self::assertSame($movementsBefore, $this->db->table('trf_movements')->count());
        self::assertSame(0, $this->db->table('trf_outbox')->count());
        self::assertSame(0, $this->db->table('trf_commands')->where('operation_key', 'settle-B-versioned')->count());
        self::assertSame('pending_reconciliation', $this->db->table('trf_reservations')->where('id', $b->reservationId)->value('state'));
        self::assertSame(3, (int) $this->db->table('trf_reservations')->where('id', $b->reservationId)->value('state_version'));
        self::assertSame('200', $this->db->table('trf_pool_balances')->sole()->held);
        self::assertSame('300', $this->db->table('trf_consent_windows')->sole()->held);
        self::assertSame([], $verify->verify(Fixture::SPACE));

        // 2. Stale expectedStateVersion and stale expectedFence -> same fail-closed version_conflict without command lock-in.
        $vcState = $this->settle('B', $b, $factB, 'settle-B-versioned', expectedStateVersion: 2);
        self::assertSame(CommandResultCode::Rejected, $vcState->command->resultCode);
        self::assertSame('version_conflict', $vcState->reason);

        $vcFence = $this->settle('B', $b, $factB, 'settle-B-versioned', expectedFence: 2);
        self::assertSame(CommandResultCode::Rejected, $vcFence->command->resultCode);
        self::assertSame('version_conflict', $vcFence->reason);
        self::assertSame(0, $this->db->table('trf_commands')->where('operation_key', 'settle-B-versioned')->count());

        // 3. Refresh current version from pending_reconciliation (v3, fence 3) and retry with the exact same operation key.
        $currentRow = $this->db->table('trf_reservations')->where('id', $b->reservationId)->sole();
        $currentVersion = SettlePlanner::settlementVersion(
            $currentRow->id,
            $currentRow->state,
            (int) $currentRow->state_version,
            (int) $currentRow->fence,
            $currentRow->dispatch_attempt,
            $currentRow->snapshot_id,
            $partsB,
        );
        self::assertNotSame($staleVersion, $currentVersion);

        $committed = $this->settle(
            'B',
            $b,
            $factB,
            'settle-B-versioned',
            expectedSettlementVersion: $currentVersion,
            expectedStateVersion: 3,
            expectedFence: 3,
        );
        self::assertSame(CommandResultCode::Succeeded, $committed->command->resultCode, $committed->reason ?? '');
        self::assertFalse($committed->replayed);
        self::assertSame(['200', '250', '0'], [$committed->included, $committed->billable, $committed->unresolved]);
        self::assertSame('period-1', $committed->periodRef);
        self::assertSame('settled', $this->db->table('trf_reservations')->where('id', $b->reservationId)->value('state'));
        self::assertSame(4, (int) $this->db->table('trf_reservations')->where('id', $b->reservationId)->value('state_version'));
        self::assertSame(1, $this->db->table('trf_outbox')->where('window_id', $this->window1Id)->count());
        self::assertSame(0, $this->db->table('trf_outbox')->where('window_id', $this->window2Id)->count());
        self::assertSame('250', $this->db->table('trf_consent_windows')->sole()->used);
        self::assertSame('0', $this->db->table('trf_consent_windows')->sole()->held);
        self::assertSame([], $verify->verify(Fixture::SPACE));
    }

    private function seedTwoPeriodFunding(string $cap, string $grantAmount): void
    {
        $now = CommandJournal::now($this->db);
        $this->period1Start = $now->modify('-1 day');
        $this->periodBoundary = $now->modify('+2 seconds');
        $this->period2End = $now->modify('+30 days');
        $this->factTimeInPeriod1 = $now;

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

        $grantArgs = ['lot-1', $owner, '1', $grantAmount, $this->period1Start, $this->period2End, Fixture::ref('evidence', 'lot-1')];
        $grant = $this->app->make(GrantLedger::class)->issueGrant(
            $this->proof(GrantLedger::ISSUE_GRANT, $this->pool, 'grant-1', GrantLedger::issueInput(...$grantArgs)),
            ...$grantArgs,
        );
        self::assertSame(CommandResultCode::Succeeded, $grant->resultCode);

        $basis = Fixture::ref('basis', 'M1');
        $payer = Fixture::ref('payer', 'M1');
        $evidence = Fixture::ref('evidence', 'M1-agreement');

        foreach (['A', 'B'] as $school) {
            $subject = Fixture::query($school)->beneficiary;
            $assignInput = AssignPlan::input(
                $draft,
                $subject,
                $this->period1Start,
                null,
                $evidence,
                slot: $school,
                fundingMode: FundingMode::Direct,
                includedBasis: $basis,
                overageBasis: $basis,
                payer: $payer,
            );
            $assigned = $this->app->make(AssignPlan::class)->assign(
                Fixture::SPACE,
                $school,
                $draft,
                $subject,
                $this->period1Start,
                null,
                0,
                'assign-'.$school,
                $this->proof(AssignPlan::ACTION, $school, 'assign-'.$school, $assignInput),
                $evidence,
                slot: $school,
                fundingMode: FundingMode::Direct,
                includedBasis: $basis,
                overageBasis: $basis,
                payer: $payer,
            );
            self::assertNull($assigned->rejection);

            $bindArgs = [$assigned->resultRef, $basis, 'direct', $subject, $this->meter, $this->pool, $this->period1Start, null, $school, '1000', $this->calendar];
            $bound = $funding->bindPool(
                $this->proof(ConfigureFunding::BIND_POOL, 'bind-'.$school, 'bind-'.$school, ConfigureFunding::bindingInput(...$bindArgs)),
                0,
                ...$bindArgs,
            );
            self::assertSame(CommandResultCode::Succeeded, $bound->resultCode);
            $this->seedHead('subject', $subject->key());
        }
        $this->seedHead('stream', AuthorityHeads::STREAM_SCOPE_KEY);

        $consent = [
            'bucket', $basis, $payer, $payer, Fixture::ref('agreement', 'M1'), '1', Fixture::ref('component', 'overage'),
            $this->meter, 'token', $cap, $this->calendar, 'postpaid', $evidence, str_repeat('b', 64), $this->period1Start, null,
            Fixture::ref('price', 'token-v1'), 'v1',
        ];
        $consentResult = $funding->setConsent(
            $this->proof(ConfigureFunding::SET_CONSENT, 'M1', 'consent-1', ConfigureFunding::consentInput(...$consent)),
            0,
            ...$consent,
        );
        self::assertSame(CommandResultCode::Succeeded, $consentResult->resultCode);

        $this->window1Id = (string) Str::uuid();
        $this->window2Id = (string) Str::uuid();
        $this->db->table('trf_stream_windows')->insert([
            [
                'space_id' => Fixture::SPACE,
                'id' => $this->window1Id,
                'export_partition' => 'M1',
                'period_ref' => 'period-1',
                'starts_at' => CatalogStore::timestamp($this->period1Start),
                'ends_at' => CatalogStore::timestamp($this->periodBoundary),
                'status' => 'open',
                'basis_refs' => CanonicalJson::encode([$basis]),
            ],
            [
                'space_id' => Fixture::SPACE,
                'id' => $this->window2Id,
                'export_partition' => 'M1',
                'period_ref' => 'period-2',
                'starts_at' => CatalogStore::timestamp($this->periodBoundary),
                'ends_at' => CatalogStore::timestamp($this->period2End),
                'status' => 'open',
                'basis_refs' => CanonicalJson::encode([$basis]),
            ],
        ]);
    }

    private function awaitNextPeriod(): void
    {
        $deadline = microtime(true) + 10.0;
        while (CommandJournal::now($this->db) <= $this->periodBoundary) {
            if (microtime(true) >= $deadline) {
                self::fail('Timed out waiting for PostgreSQL clock to cross into period-2.');
            }
            usleep(50000);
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

    /** @param array{string, string}|null $expected */
    private function reserveAndDispatch(string $school, string $work, string $maximum, DateTimeImmutable $effectiveAt, ?array $expected = null): ReservationReceipt
    {
        $query = $this->queryAt($school, $effectiveAt);
        $identity = $this->fixture->identity($query, ReserveUsage::ACTION, $work, ReserveUsage::input($query, $this->meter, $maximum));
        $held = $this->app->make(ReserveUsage::class)->reserve($identity, $query, $this->meter, $maximum);
        self::assertSame(CommandResultCode::Succeeded, $held->command->resultCode, $held->reason ?? '');
        if ($expected !== null) {
            self::assertSame($expected, [$held->includedMax, $held->billableMax]);
        }
        $attempt = 'attempt-'.$work;
        $dispatchQuery = Fixture::query($school);
        $send = $this->fixture->identity(
            $dispatchQuery,
            DispatchReservation::AUTHORIZE,
            'send-'.$work,
            DispatchReservation::input($dispatchQuery, $held->reservationId, $held->stateVersion, $held->fence, $attempt),
        );
        $dispatch = $this->app->make(DispatchReservation::class)->authorizeDispatch(
            $send,
            $dispatchQuery,
            $held->reservationId,
            $held->stateVersion,
            $held->fence,
            $attempt,
        );
        self::assertTrue($dispatch->dispatchAuthorized, $dispatch->reason ?? '');

        return $dispatch;
    }

    private function queryAt(string $school, ?DateTimeImmutable $effectiveAt = null): AccessQuery
    {
        $subject = Fixture::ref('school', $school);

        return new AccessQuery(Fixture::ref('space', Fixture::SPACE), $subject, $subject, 'tokens', effectiveAt: $effectiveAt);
    }

    private function fact(
        string $id,
        string $quantity,
        string $work,
        ReservationReceipt $hold,
        DateTimeImmutable $at,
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
            $at,
            $at->modify('+1 millisecond'),
            Fixture::ref('evidence', 'provider-final'),
            ['tokens' => $quantity],
            $work,
            $revision,
            $predecessor,
            $hold->snapshotId,
            $final,
        );
    }

    private function settle(
        string $school,
        ReservationReceipt $hold,
        UsageFact $fact,
        string $key,
        ?string $expectedSettlementVersion = null,
        ?int $expectedStateVersion = null,
        ?int $expectedFence = null,
    ): AllocationResult {
        $query = Fixture::query($school);
        $identity = $this->fixture->identity($query, SettleUsage::SETTLE, $key, SettleUsage::settleInput($query, $hold->reservationId, $fact));

        return $this->app->make(SettleUsage::class)->settle(
            $identity,
            $query,
            $hold->reservationId,
            $fact,
            $expectedSettlementVersion,
            $expectedStateVersion,
            $expectedFence,
        );
    }

    /** @return array{Process, InputStream, int} */
    private function worker(
        string $school,
        string $key,
        ReservationReceipt $hold,
        string $factId,
        string $quantity,
        string $fromIso,
        string $untilIso,
        string $pause,
    ): array {
        $input = new InputStream;
        $process = new Process([
            PHP_BINARY,
            dirname(__DIR__).'/Concurrency/q06-settle-worker.php',
            $this->schema,
            $school,
            $key,
            $hold->reservationId,
            $hold->snapshotId,
            $this->meter,
            'work-'.$school,
            (string) $hold->attempt,
            $factId,
            $quantity,
            $fromIso,
            $untilIso,
            $pause,
        ], dirname(__DIR__, 4), $_ENV + $_SERVER);
        $process->setInput($input);
        $process->setTimeout(60);
        $process->start();
        $this->workers[] = $process;
        $pid = (int) (new Barrier($process))->awaitLine('/^\d+$/');

        return [$process, $input, $pid];
    }

    /**
     * @param  list<Process>  $processes
     * @param  list<int>  $pids
     */
    private function waitForLock(array $processes, array $pids): void
    {
        $deadline = microtime(true) + 10.0;
        while (microtime(true) < $deadline) {
            foreach ($processes as $process) {
                $process->isRunning();
            }
            $waiting = $this->direct->select(
                'SELECT pid FROM pg_stat_activity WHERE pid IN ('.implode(',', array_fill(0, count($pids), '?')).") AND wait_event_type = 'Lock'",
                $pids,
            );
            if (count($waiting) === count($pids)) {
                return;
            }
            usleep(20000);
        }
        $diag = array_map(static fn (Process $p): string => $p->getOutput().$p->getErrorOutput(), $processes);
        self::fail('Timed out waiting for concurrent settlement workers to contend on PostgreSQL lock: '.implode(' | ', $diag));
    }

    /** @return array<string, mixed> */
    private function workerResult(Process $process): array
    {
        $process->wait();
        self::assertTrue($process->isSuccessful(), $process->getErrorOutput().$process->getOutput());
        $lines = array_values(array_filter(explode("\n", trim($process->getOutput()))));

        /** @var array<string, mixed> */
        return json_decode((string) end($lines), true, flags: JSON_THROW_ON_ERROR);
    }

    /** @param array<string, mixed> $payload */
    private function proof(string $kind, string $target, string $key, array $payload, int $expected = 0): AdminProof
    {
        $actor = Fixture::ref('actor', 'admin');
        $source = Fixture::ref('source', 'admin');
        $digest = AdminProof::digest($actor, $source, Fixture::SPACE, $kind, $target, $key, $expected, $payload);

        return new AdminProof($actor, $source, Fixture::SPACE, $kind, $target, $key, $digest, $this->period2End);
    }
}
