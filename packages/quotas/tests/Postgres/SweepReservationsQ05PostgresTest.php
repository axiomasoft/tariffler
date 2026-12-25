<?php

declare(strict_types=1);

namespace Tariffler\Quotas\Tests\Postgres;

use DateTimeImmutable;
use Illuminate\Database\PostgresConnection;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Orchestra\Testbench\TestCase;
use Packman\Plugins\Laravel\PluginsServiceProvider;
use Symfony\Component\Console\Command\Command as ConsoleCommand;
use Symfony\Component\Process\InputStream;
use Symfony\Component\Process\Process;
use Tariffler\Core\Access\AuthorityHeads;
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
use Tariffler\Quotas\Console\SweepReservations;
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
use Tariffler\Quotas\Usage\DispatchReservation;
use Tariffler\Quotas\Usage\ReadUsage;
use Tariffler\Quotas\Usage\ReserveUsage;
use Tariffler\Quotas\Usage\SettleUsage;
use Tariffler\Testkit\Barrier;

require_once __DIR__.'/../Concurrency/ReservationHarness.php';

final class SweepReservationsQ05PostgresTest extends TestCase
{
    private PostgresConnection $db;

    private PostgresConnection $direct;

    private Fixture $fixture;

    private string $schema;

    private string $meter;

    private string $pool;

    private FundingCalendar $calendar;

    private DateTimeImmutable $start;

    /** @var list<Process> */
    private array $workers = [];

    protected function getPackageProviders($app): array
    {
        return [PluginsServiceProvider::class, TarifflerServiceProvider::class, QuotasServiceProvider::class];
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->schema = 'q05_'.bin2hex(random_bytes(6));
        DB::connection('pgsql')->statement("CREATE SCHEMA $this->schema");
        DB::connection('pgsql')->statement('CREATE EXTENSION IF NOT EXISTS btree_gist WITH SCHEMA public');
        DB::purge('pgsql');
        $this->fixture = Fixture::configure($this->app, $this->schema);
        $this->db = CentralConnection::database();
        $this->direct = CentralConnection::database(direct: true);
        $this->app->make('migrator')->path(dirname(__DIR__, 3).'/core/database/migrations');
        $this->app->make('migrator')->path(dirname(__DIR__, 2).'/database/migrations');
        self::assertSame(0, Artisan::call('migrate', ['--database' => 'pgsql::direct', '--force' => true]), Artisan::output());
        $this->start = CommandJournal::now($this->db)->modify('-1 day');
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

    public function test_z3_expired_held_without_dispatch_releases_200_once_and_sweep_abort_before_and_after_commit_recover_cleanly(): void
    {
        $this->seedFunding('300', '200');
        $hold = $this->hold('200', 'reserve-held');
        $id = $hold->reservationId;
        self::assertNotNull($id);

        $sweep = $this->app->make(SweepReservations::class);
        $dispatch = $this->app->make(DispatchReservation::class);
        $reader = $this->app->make(ReadUsage::class);
        $query = Fixture::query('A');

        // Invalid sweep limits and CAS coordinates fail fast without touching state.
        foreach ([0, -1] as $badLimit) {
            try {
                $sweep($badLimit);
                self::fail("Expected InvalidArgumentException for limit=$badLimit");
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
        self::assertSame(ConsoleCommand::INVALID, Artisan::call('tariffler:sweep-reservations', ['--limit' => '0']));
        foreach ([
            [0, 1, ReservationState::Held],
            [1, 0, ReservationState::Held],
            [1, 1, ReservationState::PendingReconciliation],
            [1, 1, ReservationState::Expired],
        ] as [$v, $f, $state]) {
            try {
                $dispatch->escalateExpiredDispatch(Fixture::SPACE, $id, $v, $f, $state);
                self::fail('Expected InvalidArgumentException for invalid escalate coordinates');
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }

        // Before deadline: sweep scans nothing and leaves 200 held.
        self::assertSame([], $sweep());
        self::assertSame('200', $this->db->table('trf_pool_balances')->where('pool_id', $this->pool)->value('held'));

        // Abort BEFORE commit of sweep (held -> expired) via PG19 trigger: rolls back cleanly, 200 stays held.
        $this->forceDeadline($id, '-2 seconds');
        $table = $this->db->getQueryGrammar()->wrapTable('trf_reservations');
        $this->db->statement("CREATE FUNCTION q05_fail_expire() RETURNS trigger LANGUAGE plpgsql AS \$\$ BEGIN IF NEW.state = 'expired' THEN RAISE EXCEPTION 'abort before sweep expire commit' USING ERRCODE = 'P0001'; END IF; RETURN NEW; END \$\$");
        $this->db->statement("CREATE TRIGGER q05_abort_expire BEFORE UPDATE ON $table FOR EACH ROW EXECUTE FUNCTION q05_fail_expire()");
        try {
            $sweep();
            self::fail('Expected QueryException on pre-commit sweep abort.');
        } catch (QueryException $error) {
            self::assertSame('P0001', $error->errorInfo[0]);
            self::assertStringContainsString('abort before sweep expire commit', $error->getMessage());
        } finally {
            $this->db->statement("DROP TRIGGER q05_abort_expire ON $table");
            $this->db->statement('DROP FUNCTION q05_fail_expire()');
        }

        self::assertSame('held', $this->db->table('trf_reservations')->where('id', $id)->value('state'));
        self::assertSame(1, $this->db->table('trf_reservations')->where('id', $id)->value('state_version'));
        self::assertSame('200', $this->db->table('trf_pool_balances')->where('pool_id', $this->pool)->value('held'));
        self::assertSame(0, $this->db->table('trf_movements')->where('kind', 'reservation_expire')->count());

        // Abort AFTER commit: sweeper worker commits expiry and crashes before reporting back.
        [$worker] = $this->sweepWorker('sweep', '100', '', '', pause: 'crash');
        (new Barrier($worker))->awaitLine('/^committed$/');
        $worker->stop(0);

        $row = $this->db->table('trf_reservations')->where('id', $id)->sole();
        self::assertSame('expired', $row->state);
        self::assertSame(2, $row->state_version);
        self::assertSame(2, $row->fence);
        self::assertNull($row->dispatch_attempt);
        self::assertSame('0', $this->db->table('trf_pool_balances')->where('pool_id', $this->pool)->value('held'));
        self::assertSame('0', $this->db->table('trf_grants')->sole()->held);
        self::assertSame('0', $this->db->table('trf_binding_windows')->sole()->held);
        self::assertSame('200', $reader->remaining($query, $this->meter)['available']);

        // Second sweep after crash returns empty list; 200 was released exactly once.
        self::assertSame([], $sweep());
        $expireMoves = $this->db->table('trf_movements')->where('kind', 'reservation_expire')->get()->all();
        self::assertCount(1, $expireMoves);
        self::assertSame('-200', $expireMoves[0]->delta_held);

        // Direct replay of the same sweep coordinates is idempotent with zero extra movements.
        $replay = $dispatch->escalateExpiredDispatch(Fixture::SPACE, $id, 1, 1, ReservationState::Held);
        self::assertTrue($replay->command->replayed);
        self::assertSame(ReservationState::Expired, $replay->state);
        self::assertSame(1, $this->db->table('trf_movements')->where('kind', 'reservation_expire')->count());
        self::assertSame([], $this->app->make(VerifyProjections::class)->verify(Fixture::SPACE));
    }

    public function test_z3_concurrent_sweep_loses_to_renew_without_releasing_and_resumes_on_current_row(): void
    {
        $this->seedFunding('300', '200');
        $hold = $this->hold('200', 'reserve-renew');
        $id = $hold->reservationId;
        self::assertNotNull($id);

        $query = Fixture::query('A');
        $dispatch = $this->app->make(DispatchReservation::class);
        $sweep = $this->app->make(SweepReservations::class);

        $newLease = $hold->leaseUntil->modify('+10 seconds');
        $renewId = $this->fixture->identity($query, DispatchReservation::RENEW, 'renew-race', DispatchReservation::input($query, $id, 1, 1, leaseUntil: $newLease));
        $preparedRenew = $dispatch->prepareRenew($renewId, $query, $id, 1, 1, $newLease);

        // Start a live PG19 sweep worker holding the stale (1, 1, held) coordinates.
        [$worker, $pipe, $pid] = $this->sweepWorker('escalate', $id, '1', ReservationState::Held->value, waitForStart: true);

        // Execute renew in main TX (acquires row lock on trf_reservations), let sweep worker block on the row lock, then commit renew.
        $this->db->beginTransaction();
        try {
            $inTxRenew = $dispatch->executePreparedDispatch($this->db, $preparedRenew);
            self::assertSame(CommandResultCode::Succeeded, $inTxRenew->command->resultCode);
            self::assertSame(2, $inTxRenew->stateVersion);
            $pipe->write("run\n");
            $pipe->close();
            $this->awaitLock($worker, $pid, 'trf_reservations');
            $this->db->commit();
        } catch (\Throwable $error) {
            if ($this->db->transactionLevel() > 0) {
                $this->db->rollBack();
            }
            throw $error;
        }

        // Unblocked sweep worker re-reads locked row (2, 2), rejects as stale, and releases nothing.
        $staleResult = $this->workerResult($worker);
        self::assertSame('rejected', $staleResult['code']);
        self::assertSame('stale', $staleResult['reason']);
        self::assertFalse($staleResult['send']);

        $row = $this->db->table('trf_reservations')->where('id', $id)->sole();
        self::assertSame('held', $row->state);
        self::assertSame(2, $row->state_version);
        self::assertSame(2, $row->fence);
        self::assertNull($row->dispatch_attempt);
        self::assertSame('200', $this->db->table('trf_pool_balances')->where('pool_id', $this->pool)->value('held'));
        self::assertSame(0, $this->db->table('trf_movements')->where('kind', 'reservation_expire')->count());

        // Sweeping the current renewed row before its new deadline returns lease_not_due (no journal lock-out).
        $notDue = $dispatch->escalateExpiredDispatch(Fixture::SPACE, $id, 2, 2, ReservationState::Held);
        self::assertSame('lease_not_due', $notDue->reason);
        self::assertSame('held', $this->db->table('trf_reservations')->where('id', $id)->value('state'));

        // Once the renewed lease expires, resuming sweep from the current row (2, 2) releases 200 exactly once.
        $this->forceDeadline($id, '-1 second');
        [$expired] = $sweep();
        self::assertSame(ReservationState::Expired, $expired->state);
        self::assertSame(3, $expired->stateVersion);
        self::assertSame(3, $expired->fence);
        self::assertSame([], $sweep());
        self::assertSame('0', $this->db->table('trf_pool_balances')->where('pool_id', $this->pool)->value('held'));
        self::assertSame(1, $this->db->table('trf_movements')->where('kind', 'reservation_expire')->count());
        self::assertSame([], $this->app->make(VerifyProjections::class)->verify(Fixture::SPACE));
    }

    public function test_z3_concurrent_sweep_loses_to_committed_dispatch_and_escalates_expired_dispatch_to_pending_reconciliation(): void
    {
        $this->seedFunding('300', '150');
        $hold = $this->hold('200', 'reserve-dispatch-race');
        $id = $hold->reservationId;
        self::assertNotNull($id);

        $query = Fixture::query('A');
        $dispatch = $this->app->make(DispatchReservation::class);
        $sweep = $this->app->make(SweepReservations::class);

        $authId = $this->fixture->identity($query, DispatchReservation::AUTHORIZE, 'auth-race', DispatchReservation::input($query, $id, 1, 1, 'attempt-race-1'));
        $preparedAuth = $dispatch->prepareAuthorize($authId, $query, $id, 1, 1, 'attempt-race-1');

        // Start a live PG19 sweep worker holding the stale (1, 1, held) coordinates.
        [$worker, $pipe, $pid] = $this->sweepWorker('escalate', $id, '1', ReservationState::Held->value, waitForStart: true);

        // Execute authorizeDispatch in main TX (acquires row lock), let sweep worker queue on trf_reservations, then commit dispatch.
        $this->db->beginTransaction();
        try {
            $inTxAuth = $dispatch->executePreparedDispatch($this->db, $preparedAuth);
            self::assertSame(CommandResultCode::Succeeded, $inTxAuth->command->resultCode);
            self::assertSame(ReservationState::Dispatching, $inTxAuth->state);
            $pipe->write("run\n");
            $pipe->close();
            $this->awaitLock($worker, $pid, 'trf_reservations');
            $this->db->commit();
        } catch (\Throwable $error) {
            if ($this->db->transactionLevel() > 0) {
                $this->db->rollBack();
            }
            throw $error;
        }

        // Unblocked sweep worker re-reads locked row (dispatching, v=2, f=2, attempt-race-1), rejects as stale, releases 0.
        $staleResult = $this->workerResult($worker);
        self::assertSame('rejected', $staleResult['code']);
        self::assertSame('stale', $staleResult['reason']);
        self::assertSame('dispatching', $this->db->table('trf_reservations')->where('id', $id)->value('state'));
        self::assertSame('150', $this->db->table('trf_grants')->sole()->held);
        self::assertSame('50', $this->db->table('trf_consent_windows')->sole()->held);
        self::assertSame(0, $this->db->table('trf_movements')->where('kind', 'reservation_expire')->count());

        // Force dispatching lease expiry; abort BEFORE commit of escalation (dispatching -> pending_reconciliation) via trigger.
        $this->forceDeadline($id, '-1 second');
        $table = $this->db->getQueryGrammar()->wrapTable('trf_reservations');
        $this->db->statement("CREATE FUNCTION q05_fail_pending() RETURNS trigger LANGUAGE plpgsql AS \$\$ BEGIN IF NEW.state = 'pending_reconciliation' THEN RAISE EXCEPTION 'abort before pending_reconciliation commit' USING ERRCODE = 'P0001'; END IF; RETURN NEW; END \$\$");
        $this->db->statement("CREATE TRIGGER q05_abort_pending BEFORE UPDATE ON $table FOR EACH ROW EXECUTE FUNCTION q05_fail_pending()");
        try {
            $sweep();
            self::fail('Expected QueryException on pre-commit pending_reconciliation abort.');
        } catch (QueryException $error) {
            self::assertSame('P0001', $error->errorInfo[0]);
            self::assertStringContainsString('abort before pending_reconciliation commit', $error->getMessage());
        } finally {
            $this->db->statement("DROP TRIGGER q05_abort_pending ON $table");
            $this->db->statement('DROP FUNCTION q05_fail_pending()');
        }
        self::assertSame('dispatching', $this->db->table('trf_reservations')->where('id', $id)->value('state'));
        self::assertSame(2, $this->db->table('trf_reservations')->where('id', $id)->value('state_version'));

        // Abort AFTER commit: sweeper worker commits pending_reconciliation and crashes before reporting.
        [$crashWorker] = $this->sweepWorker('sweep', '100', '', '', pause: 'crash');
        (new Barrier($crashWorker))->awaitLine('/^committed$/');
        $crashWorker->stop(0);

        $row = $this->db->table('trf_reservations')->where('id', $id)->sole();
        self::assertSame('pending_reconciliation', $row->state);
        self::assertSame(3, $row->state_version);
        self::assertSame(3, $row->fence);
        self::assertSame('attempt-race-1', $row->dispatch_attempt);

        // Second sweep returns [] and retains 200 (150 included + 50 paid) without creating movements.
        self::assertSame([], $sweep());
        self::assertSame('150', $this->db->table('trf_grants')->sole()->held);
        self::assertSame('50', $this->db->table('trf_consent_windows')->sole()->held);
        self::assertSame(0, $this->db->table('trf_movements')->where('kind', 'reservation_expire')->count());
        self::assertSame(0, $this->db->table('trf_movements')->where('kind', 'reservation_release')->count());
        self::assertSame([], $this->app->make(VerifyProjections::class)->verify(Fixture::SPACE));
    }

    public function test_e4_1_no_final_partial_stream_interrupt_keeps_200_held_with_no_final_charge_and_recovers_via_release_or_settle(): void
    {
        $this->seedFunding('300', '150');
        $query = Fixture::query('A');
        $dispatch = $this->app->make(DispatchReservation::class);
        $settle = $this->app->make(SettleUsage::class);
        $reader = $this->app->make(ReadUsage::class);
        $sweep = $this->app->make(SweepReservations::class);

        // Branch A (E4.1/no-final -> confirmed no-effect -> release):
        $holdA = $this->hold('200', 'e41-reserve-a');
        $idA = $holdA->reservationId;
        self::assertNotNull($idA);
        $authAId = $this->fixture->identity($query, DispatchReservation::AUTHORIZE, 'e41-auth-a', DispatchReservation::input($query, $idA, 1, 1, 'attempt-stream-a'));
        $authA = $dispatch->authorizeDispatch($authAId, $query, $idA, 1, 1, 'attempt-stream-a');
        self::assertTrue($authA->dispatchAuthorized);

        // Stream interrupted after partial chunk with final_evidence=null; lease expires -> sweep twice.
        $this->forceDeadline($idA, '-1 second');
        [$pendingA] = $sweep();
        self::assertSame(ReservationState::PendingReconciliation, $pendingA->state);
        self::assertSame(3, $pendingA->stateVersion);
        self::assertSame('attempt-stream-a', $pendingA->attempt);
        self::assertFalse($pendingA->dispatchAuthorized);
        self::assertSame([], $sweep());

        // E4.1/no-final assertions: release=false (200 held), customer_final_charge=false (no revision, no allocation, no outbox).
        self::assertSame('150', $this->db->table('trf_grants')->sole()->held);
        self::assertSame('50', $this->db->table('trf_consent_windows')->sole()->held);
        self::assertSame(0, $this->db->table('trf_usage_revisions')->count());
        self::assertSame(0, $this->db->table('trf_usage_allocations')->count());
        self::assertSame(0, $this->db->table('trf_outbox')->count());

        // No new dispatch, no unverified release, no wrong-attempt release.
        $retryA = $this->fixture->identity($query, DispatchReservation::AUTHORIZE, 'e41-retry-a', DispatchReservation::input($query, $idA, 3, 3, 'attempt-stream-a2'));
        self::assertSame('stale', $dispatch->authorizeDispatch($retryA, $query, $idA, 3, 3, 'attempt-stream-a2')->reason);
        $noEffectRef = Fixture::ref('receipt', 'e41-zero-a');
        $unauthRel = $this->fixture->identity($query, DispatchReservation::NO_EFFECT, 'e41-unauth-rel', DispatchReservation::input($query, $idA, 3, 3, 'attempt-stream-a', noEffect: $noEffectRef));
        self::assertSame('authority_unavailable', $dispatch->release($unauthRel, $query, $idA, 3, 3, 'attempt-stream-a', $noEffectRef)->reason);

        // Duty officer confirms no effect -> release frees 200 once.
        $this->fixture->noEffect = true;
        $wrongAttRel = $this->fixture->identity($query, DispatchReservation::NO_EFFECT, 'e41-wrong-att', DispatchReservation::input($query, $idA, 3, 3, 'attempt-wrong', noEffect: $noEffectRef));
        self::assertSame('stale', $dispatch->release($wrongAttRel, $query, $idA, 3, 3, 'attempt-wrong', $noEffectRef)->reason);
        $okRelId = $this->fixture->identity($query, DispatchReservation::NO_EFFECT, 'e41-ok-rel', DispatchReservation::input($query, $idA, 3, 3, 'attempt-stream-a', noEffect: $noEffectRef));
        $relA = $dispatch->release($okRelId, $query, $idA, 3, 3, 'attempt-stream-a', $noEffectRef);
        self::assertSame(CommandResultCode::Succeeded, $relA->command->resultCode);
        self::assertSame(ReservationState::Released, $relA->state);
        self::assertSame('0', $this->db->table('trf_grants')->sole()->held);
        self::assertSame('0', $this->db->table('trf_consent_windows')->sole()->held);

        // Branch B (E4.1/no-final -> confirmed final evidence -> settle on original attempt):
        $this->fixture->noEffect = false;
        $holdB = $this->hold('200', 'e41-reserve-b');
        $idB = $holdB->reservationId;
        self::assertNotNull($idB);
        $authBId = $this->fixture->identity($query, DispatchReservation::AUTHORIZE, 'e41-auth-b', DispatchReservation::input($query, $idB, 1, 1, 'attempt-stream-b'));
        self::assertTrue($dispatch->authorizeDispatch($authBId, $query, $idB, 1, 1, 'attempt-stream-b')->dispatchAuthorized);

        $this->forceDeadline($idB, '-1 second');
        [$pendingB] = $sweep();
        self::assertSame(ReservationState::PendingReconciliation, $pendingB->state);
        self::assertSame([], $sweep());
        self::assertSame('150', $this->db->table('trf_grants')->sole()->held);
        self::assertSame('50', $this->db->table('trf_consent_windows')->sole()->held);
        self::assertSame(0, $this->db->table('trf_usage_revisions')->count());

        $at = CommandJournal::now($this->db);
        $factB = new UsageFact(
            Fixture::ref('source', 'worker'),
            'e41-fact-b',
            'attempt-stream-b',
            $this->meter,
            'token',
            '180',
            $this->start,
            $at,
            Fixture::ref('evidence', 'provider-final'),
            workRef: 'e41-reserve-b',
        );
        $settleBId = $this->fixture->identity($query, SettleUsage::SETTLE, 'e41-settle-b', SettleUsage::settleInput($query, $idB, $factB));
        $settledB = $settle->settle($settleBId, $query, $idB, $factB);
        self::assertSame(CommandResultCode::Succeeded, $settledB->command->resultCode);
        self::assertSame('150', $settledB->included);
        self::assertSame('30', $settledB->billable);
        self::assertSame(1, $this->db->table('trf_usage_revisions')->count());
        self::assertSame(ReservationState::Settled, $reader->status($authBId)?->currentState);
        self::assertSame('0', $this->db->table('trf_grants')->sole()->held);
        self::assertSame('150', $this->db->table('trf_grants')->sole()->used);
        self::assertSame('0', $this->db->table('trf_consent_windows')->sole()->held);
        self::assertSame('30', $this->db->table('trf_consent_windows')->sole()->used);
        self::assertSame([], $this->app->make(VerifyProjections::class)->verify(Fixture::SPACE));
    }

    public function test_return_check_stop_sweeper_mid_batch_reread_versions_and_resume_via_artisan_command(): void
    {
        $this->seedFunding('300', '400');
        $query = Fixture::query('A');
        $dispatch = $this->app->make(DispatchReservation::class);
        $reader = $this->app->make(ReadUsage::class);

        $hold1 = $this->hold('200', 'batch-held');
        $id1 = $hold1->reservationId;
        self::assertNotNull($id1);
        $hold1Identity = $this->fixture->identity($query, ReserveUsage::ACTION, 'batch-held', ReserveUsage::input($query, $this->meter, '200'));

        $hold2 = $this->hold('200', 'batch-dispatched');
        $id2 = $hold2->reservationId;
        self::assertNotNull($id2);
        $auth2Id = $this->fixture->identity($query, DispatchReservation::AUTHORIZE, 'batch-auth-2', DispatchReservation::input($query, $id2, 1, 1, 'attempt-batch-2'));
        self::assertTrue($dispatch->authorizeDispatch($auth2Id, $query, $id2, 1, 1, 'attempt-batch-2')->dispatchAuthorized);

        // Make R1 (held) due earlier than R2 (dispatching), then stop sweeper after 1 item (--limit=1).
        $this->forceDeadline($id1, '-5 seconds');
        $this->forceDeadline($id2, '-2 seconds');
        self::assertSame(0, Artisan::call('tariffler:sweep-reservations', ['--limit' => '1']));
        self::assertStringContainsString('Processed 1 reservations.', Artisan::output());

        // Re-read current versions and attempts after stopping sweeper.
        $status1 = $reader->status($hold1Identity);
        $status2 = $reader->status($auth2Id);
        self::assertNotNull($status1);
        self::assertNotNull($status2);
        self::assertSame(ReservationState::Expired, $status1->currentState);
        self::assertSame(2, $status1->currentStateVersion);
        self::assertNull($status1->currentAttempt);
        self::assertSame(ReservationState::Dispatching, $status2->currentState);
        self::assertSame(2, $status2->currentStateVersion);
        self::assertSame('attempt-batch-2', $status2->currentAttempt);
        self::assertSame('200', $this->db->table('trf_pool_balances')->where('pool_id', $this->pool)->value('held'));

        // Resume sweeper from current rows: R2 moves to pending_reconciliation, 200 remains held.
        self::assertSame(0, Artisan::call('tariffler:sweep-reservations', ['--limit' => '10']));
        self::assertStringContainsString('Processed 1 reservations.', Artisan::output());
        $status2After = $reader->status($auth2Id);
        self::assertNotNull($status2After);
        self::assertSame(ReservationState::PendingReconciliation, $status2After->currentState);
        self::assertSame(3, $status2After->currentStateVersion);
        self::assertSame('attempt-batch-2', $status2After->currentAttempt);
        self::assertSame('200', $this->db->table('trf_pool_balances')->where('pool_id', $this->pool)->value('held'));

        // Next sweep is a no-op.
        self::assertSame(0, Artisan::call('tariffler:sweep-reservations', ['--limit' => '10']));
        self::assertStringContainsString('Processed 0 reservations.', Artisan::output());
        self::assertSame('200', $this->db->table('trf_pool_balances')->where('pool_id', $this->pool)->value('held'));
        self::assertSame([], $this->app->make(VerifyProjections::class)->verify(Fixture::SPACE));
    }

    private function seedFunding(string $cap, string $initial): void
    {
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
        $published = $publisher->publish(Fixture::SPACE, $draft, 2, 'publish',
            $this->proof(PublishPlanVersion::ACTION, $draft, 'publish', $publisher->input(Fixture::SPACE, $draft), 2));
        self::assertNull($published->rejection);

        $this->meter = (string) Str::uuid();
        $this->db->table('trf_meters')->insert([
            'space_id' => Fixture::SPACE, 'id' => $this->meter, 'meter_key' => 'token', 'version' => 'v1', 'unit' => 'token',
            'scale' => 0, 'aggregation' => 'additive', 'dimension_schema' => '{}', 'handler_id' => 'tokens',
            'handler_version' => 'v1', 'digest' => str_repeat('a', 64),
        ]);
        $owner = Fixture::ref('owner', 'A');
        $funding = $this->app->make(ConfigureFunding::class);
        $poolArgs = [$owner, $this->meter, PoolMode::FiniteGrants, $this->calendar];
        $poolReceipt = $funding->registerPool(
            $this->proof(ConfigureFunding::REGISTER_POOL, 'pool-A', 'pool-A', ConfigureFunding::poolInput(...$poolArgs)), ...$poolArgs,
        );
        self::assertSame(CommandResultCode::Succeeded, $poolReceipt->resultCode);
        $this->pool = $poolReceipt->resultRef;
        $grantArgs = ['initial', $owner, '1', $initial, $this->start, $this->start->modify('+30 days'), Fixture::ref('evidence', 'grant')];
        $grant = $this->app->make(GrantLedger::class)->issueGrant(
            $this->proof(GrantLedger::ISSUE_GRANT, $this->pool, 'grant-A', GrantLedger::issueInput(...$grantArgs)), ...$grantArgs,
        );
        self::assertSame(CommandResultCode::Succeeded, $grant->resultCode);

        $basis = Fixture::ref('basis', 'M1');
        $payer = Fixture::ref('payer', 'M1');
        $evidence = Fixture::ref('evidence', 'agreement');
        $subject = Fixture::query('A')->beneficiary;
        $assignInput = AssignPlan::input($draft, $subject, $this->start, null, $evidence, slot: 'A',
            fundingMode: FundingMode::Direct, includedBasis: $basis, overageBasis: $basis, payer: $payer);
        $assigned = $this->app->make(AssignPlan::class)->assign(
            Fixture::SPACE, 'A', $draft, $subject, $this->start, null, 0, 'assign-A',
            $this->proof(AssignPlan::ACTION, 'A', 'assign-A', $assignInput), $evidence,
            slot: 'A', fundingMode: FundingMode::Direct, includedBasis: $basis, overageBasis: $basis, payer: $payer,
        );
        self::assertNull($assigned->rejection);

        $bindArgs = [$assigned->resultRef, $basis, 'direct', $subject, $this->meter, $this->pool, $this->start, null, 'A', '1000', $this->calendar];
        $bound = $funding->bindPool($this->proof(ConfigureFunding::BIND_POOL, 'bind-A', 'bind-A', ConfigureFunding::bindingInput(...$bindArgs)), 0, ...$bindArgs);
        self::assertSame(CommandResultCode::Succeeded, $bound->resultCode);

        $this->seedHead('subject', $subject->key());
        $this->seedHead('stream', AuthorityHeads::STREAM_SCOPE_KEY);

        $consent = ['bucket', $basis, $payer, $payer, Fixture::ref('agreement', 'M1'), '1', Fixture::ref('component', 'overage'),
            $this->meter, 'token', $cap, $this->calendar, 'postpaid', $evidence, str_repeat('b', 64), $this->start, null,
            Fixture::ref('price', 'token-v1'), 'v1'];
        $consentResult = $funding->setConsent($this->proof(ConfigureFunding::SET_CONSENT, 'M1', 'consent', ConfigureFunding::consentInput(...$consent)), 0, ...$consent);
        self::assertSame(CommandResultCode::Succeeded, $consentResult->resultCode);

        $this->db->table('trf_stream_windows')->insert([
            'space_id' => Fixture::SPACE, 'id' => (string) Str::uuid(), 'export_partition' => 'M1', 'period_ref' => 'period',
            'starts_at' => CatalogStore::timestamp($this->start), 'ends_at' => CatalogStore::timestamp($this->start->modify('+3 days')),
            'basis_refs' => CanonicalJson::encode([$basis]),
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

    private function proof(string $action, string $resource, string $key, array $input, int $revision = 0): AdminProof
    {
        $actor = Fixture::ref('actor', 'admin');
        $source = Fixture::ref('source', 'admin');
        $digest = AdminProof::digest($actor, $source, Fixture::SPACE, $action, $resource, $key, $revision, $input);

        return new AdminProof($actor, $source, Fixture::SPACE, $action, $resource, $key, $digest, $this->start->modify('+2 days'));
    }

    private function hold(string $quantity, string $operationKey): ReservationReceipt
    {
        $query = Fixture::query('A');
        $identity = $this->fixture->identity($query, ReserveUsage::ACTION, $operationKey, ReserveUsage::input($query, $this->meter, $quantity));
        $receipt = $this->app->make(ReserveUsage::class)->reserve($identity, $query, $this->meter, $quantity);
        self::assertSame(CommandResultCode::Succeeded, $receipt->command->resultCode, (string) $receipt->reason);

        return $receipt;
    }

    private function forceDeadline(string $id, string $offset): void
    {
        $this->db->table('trf_reservations')->where('id', $id)
            ->update(['lease_until' => CatalogStore::timestamp(CommandJournal::now($this->db)->modify($offset))]);
    }

    /** @return array{Process, InputStream, int} */
    private function sweepWorker(
        string $mode,
        string $arg1,
        string $arg2,
        string $arg3,
        string $pause = '',
        bool $waitForStart = false,
    ): array {
        $pipe = new InputStream;
        $worker = new Process([
            PHP_BINARY, dirname(__DIR__).'/Concurrency/q05-sweep-worker.php',
            $this->schema, $mode, $arg1, $arg2, $arg3, $pause,
        ], input: $pipe, timeout: 20);
        $this->workers[] = $worker;
        $worker->start();
        $pid = (int) (new Barrier($worker))->awaitLine('/^\d+$/');
        self::assertGreaterThan(0, $pid);
        self::assertNotSame($this->db->scalar('SELECT pg_backend_pid()'), $pid);
        if ($waitForStart) {
            return [$worker, $pipe, $pid];
        }
        $pipe->write("run\n");
        if ($pause === '') {
            $pipe->close();
        }

        return [$worker, $pipe, $pid];
    }

    private function awaitLock(Process $worker, int $pid, string $table): void
    {
        $until = microtime(true) + 4;
        do {
            $worker->isRunning();
            $waiting = $this->direct->scalar(
                "SELECT EXISTS (SELECT 1 FROM pg_stat_activity WHERE pid = ? AND wait_event_type = 'Lock' AND query LIKE ?)",
                [$pid, '%'.Fixture::PREFIX.$table.'%'], false,
            );
            if ($waiting) {
                return;
            }
            usleep(10000);
        } while ($worker->isRunning() && microtime(true) < $until);
        self::fail("Worker did not wait on $table. ".$worker->getOutput().$worker->getErrorOutput());
    }

    /** @return array<string, mixed> */
    private function workerResult(Process $worker): array
    {
        self::assertSame(0, $worker->wait(), $worker->getOutput().$worker->getErrorOutput());
        $lines = explode("\n", trim($worker->getOutput()));

        /** @var array<string, mixed> */
        return json_decode((string) end($lines), true, flags: JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
    }
}
