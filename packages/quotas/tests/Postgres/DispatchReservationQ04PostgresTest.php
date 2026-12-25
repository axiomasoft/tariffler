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
use RuntimeException;
use Symfony\Component\Process\InputStream;
use Symfony\Component\Process\Process;
use Tariffler\Core\Access\AuthorityHeads;
use Tariffler\Core\Catalog\AssignPlan;
use Tariffler\Core\Catalog\BuiltinFeatureEvaluator;
use Tariffler\Core\Catalog\PublishPlanVersion;
use Tariffler\Core\Data\AdminProof;
use Tariffler\Core\Data\CanonicalJson;
use Tariffler\Core\Data\CommandIdentity;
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

final class DispatchReservationQ04PostgresTest extends TestCase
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
        $this->schema = 'q04_'.bin2hex(random_bytes(6));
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

    public function test_renew_is_separated_from_dispatch_and_rejects_stale_version_mixed_args_and_post_dispatch_renew(): void
    {
        $this->seedFunding('300', '200');
        $hold = $this->hold('200');
        $id = $hold->reservationId;
        self::assertNotNull($id);
        self::assertSame(ReservationState::Held, $hold->state);
        self::assertSame(1, $hold->stateVersion);
        self::assertSame(1, $hold->fence);
        self::assertNull($hold->attempt);
        self::assertFalse($hold->dispatchAuthorized);

        $query = Fixture::query('A');
        $dispatch = $this->app->make(DispatchReservation::class);
        $reader = $this->app->make(ReadUsage::class);

        // Mixed transition arguments must fail before touching the database.
        $newLease = $hold->leaseUntil->modify('+10 seconds');
        foreach ([
            [DispatchReservation::RENEW, 'att-mixed', $newLease, null],
            [DispatchReservation::AUTHORIZE, 'att-mixed', $newLease, null],
            [DispatchReservation::AUTHORIZE, 'att-mixed', null, Fixture::ref('receipt', 'zero')],
            [DispatchReservation::RENEW, null, $newLease, Fixture::ref('receipt', 'zero')],
        ] as [$action, $attempt, $lease, $noEffect]) {
            $mixedId = $this->fixture->identity($query, $action, 'mixed-'.$action, DispatchReservation::input($query, $id, 1, 1, $attempt, $lease, $noEffect));
            try {
                $dispatch->prepareDispatch($mixedId, $query, $action, $id, 1, 1, $attempt, $lease, $noEffect);
                self::fail("Mixed arguments accepted for $action");
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }

        // Lease boundary violations on renew are rejected without advancing state_version/fence.
        $sameLeaseId = $this->fixture->identity($query, DispatchReservation::RENEW, 'renew-same', DispatchReservation::input($query, $id, 1, 1, leaseUntil: $hold->leaseUntil));
        self::assertSame('lease_outside_admission', $dispatch->renew($sameLeaseId, $query, $id, 1, 1, $hold->leaseUntil)->reason);
        $beyondAdmission = $hold->leaseUntil->modify('+10 minutes');
        $beyondId = $this->fixture->identity($query, DispatchReservation::RENEW, 'renew-beyond', DispatchReservation::input($query, $id, 1, 1, leaseUntil: $beyondAdmission));
        self::assertSame('lease_outside_admission', $dispatch->renew($beyondId, $query, $id, 1, 1, $beyondAdmission)->reason);

        // Valid renew: stays held, bumps state_version/fence 1 -> 2, leaves attempt null, never authorizes dispatch.
        $renewId = $this->fixture->identity($query, DispatchReservation::RENEW, 'renew-1', DispatchReservation::input($query, $id, 1, 1, leaseUntil: $newLease));
        $renewed = $dispatch->renew($renewId, $query, $id, 1, 1, $newLease);
        self::assertSame(CommandResultCode::Succeeded, $renewed->command->resultCode);
        self::assertSame(ReservationState::Held, $renewed->state);
        self::assertSame(2, $renewed->stateVersion);
        self::assertSame(2, $renewed->fence);
        self::assertNull($renewed->attempt);
        self::assertFalse($renewed->dispatchAuthorized);

        // Dispatch attempt using the OLD (pre-renew) version/fence (1, 1) must be rejected as stale.
        $staleAuthId = $this->fixture->identity($query, DispatchReservation::AUTHORIZE, 'auth-stale', DispatchReservation::input($query, $id, 1, 1, 'attempt-stale'));
        $staleAuth = $dispatch->authorizeDispatch($staleAuthId, $query, $id, 1, 1, 'attempt-stale');
        self::assertSame(CommandResultCode::Rejected, $staleAuth->command->resultCode);
        self::assertSame('stale', $staleAuth->reason);
        self::assertFalse($staleAuth->dispatchAuthorized);

        // Stale renew (1, 1) must also be rejected.
        $laterLease = $newLease->modify('+10 seconds');
        $staleRenewId = $this->fixture->identity($query, DispatchReservation::RENEW, 'renew-stale', DispatchReservation::input($query, $id, 1, 1, leaseUntil: $laterLease));
        self::assertSame('stale', $dispatch->renew($staleRenewId, $query, $id, 1, 1, $laterLease)->reason);

        // Foreign source cannot authorize dispatch on another source's reservation.
        $foreignInput = DispatchReservation::input($query, $id, 2, 2, 'attempt-foreign');
        $foreignIdentity = CommandIdentity::fromPayload($query->space, Fixture::ref('source', 'foreign'), DispatchReservation::AUTHORIZE, 'auth-foreign', $foreignInput);
        $this->fixture->digest = $foreignIdentity->inputDigest;
        $foreignAuth = $dispatch->authorizeDispatch($foreignIdentity, $query, $id, 2, 2, 'attempt-foreign');
        self::assertSame('reservation_unavailable', $foreignAuth->reason);
        self::assertFalse($foreignAuth->dispatchAuthorized);

        // Authorize on CURRENT version/fence (2, 2) succeeds exactly once with bound attempt key.
        $authId = $this->fixture->identity($query, DispatchReservation::AUTHORIZE, 'auth-1', DispatchReservation::input($query, $id, 2, 2, 'attempt-1'));
        $authorized = $dispatch->authorizeDispatch($authId, $query, $id, 2, 2, 'attempt-1');
        self::assertSame(CommandResultCode::Succeeded, $authorized->command->resultCode);
        self::assertSame(ReservationState::Dispatching, $authorized->state);
        self::assertSame(3, $authorized->stateVersion);
        self::assertSame(3, $authorized->fence);
        self::assertSame('attempt-1', $authorized->attempt);
        self::assertTrue($authorized->dispatchAuthorized);

        // Renew after dispatch is rejected at both old (2, 2) and current (3, 3) coordinates.
        foreach ([[2, 2, 'renew-after-old'], [3, 3, 'renew-after-current']] as [$v, $f, $op]) {
            $postRenewId = $this->fixture->identity($query, DispatchReservation::RENEW, $op, DispatchReservation::input($query, $id, $v, $f, leaseUntil: $laterLease));
            $postRenew = $dispatch->renew($postRenewId, $query, $id, $v, $f, $laterLease);
            self::assertSame('stale', $postRenew->reason);
            self::assertFalse($postRenew->dispatchAuthorized);
        }

        // Replaying the historical renew receipt never grants dispatch authority and status exposes live dispatching state.
        $this->fixture->digest = $renewId->inputDigest;
        $renewReplay = $dispatch->renew($renewId, $query, $id, 1, 1, $newLease);
        self::assertTrue($renewReplay->command->replayed);
        self::assertSame(ReservationState::Held, $renewReplay->state);
        self::assertFalse($renewReplay->dispatchAuthorized);

        $renewStatus = $reader->status($renewId);
        self::assertNotNull($renewStatus);
        self::assertSame(ReservationState::Dispatching, $renewStatus->currentState);
        self::assertSame(3, $renewStatus->currentStateVersion);
        self::assertSame(3, $renewStatus->currentFence);
        self::assertSame('attempt-1', $renewStatus->currentAttempt);
        self::assertFalse($renewStatus->dispatchAuthorized);
        self::assertSame([], $this->app->make(VerifyProjections::class)->verify(Fixture::SPACE));
    }

    public function test_two_concurrent_workers_racing_on_one_current_reservation_grant_exactly_one_attempt(): void
    {
        $this->seedFunding('300', '200');
        $hold = $this->hold('200');
        $id = $hold->reservationId;
        self::assertNotNull($id);

        $query = Fixture::query('A');
        $dispatch = $this->app->make(DispatchReservation::class);
        $newLease = $hold->leaseUntil->modify('+10 seconds');
        $renewId = $this->fixture->identity($query, DispatchReservation::RENEW, 'renew-race', DispatchReservation::input($query, $id, 1, 1, leaseUntil: $newLease));
        $renewed = $dispatch->renew($renewId, $query, $id, 1, 1, $newLease);
        self::assertSame(2, $renewed->stateVersion);
        self::assertSame(2, $renewed->fence);
        self::assertFalse($renewed->dispatchAuthorized);

        // Start two distinct PG19 worker processes paused before running, hold the row lock, let both queue on PG19, then release.
        [$w1, $p1, $pid1] = $this->dispatchWorker('exec-1', $id, 2, 'attempt-worker-1', waitForStart: true);
        [$w2, $p2, $pid2] = $this->dispatchWorker('exec-2', $id, 2, 'attempt-worker-2', waitForStart: true);
        self::assertNotSame($pid1, $pid2);

        $this->db->beginTransaction();
        try {
            $this->db->table('trf_reservations')->where('id', $id)->lock('for no key update')->sole();
            $p1->write("run\n");
            $p1->close();
            $p2->write("run\n");
            $p2->close();
            $this->awaitLock($w1, $pid1, 'trf_reservations');
            $this->awaitLock($w2, $pid2, 'trf_reservations');
        } finally {
            $this->db->rollBack();
        }

        $r1 = $this->workerResult($w1);
        $r2 = $this->workerResult($w2);
        $results = [$r1, $r2];
        $winners = array_values(array_filter($results, static fn (array $r): bool => $r['send'] === true));
        $losers = array_values(array_filter($results, static fn (array $r): bool => $r['send'] === false));

        self::assertCount(1, $winners, json_encode($results, JSON_THROW_ON_ERROR));
        self::assertCount(1, $losers, json_encode($results, JSON_THROW_ON_ERROR));
        self::assertSame('succeeded', $winners[0]['code']);
        self::assertSame('dispatching', $winners[0]['state']);
        self::assertSame(3, $winners[0]['state_version']);
        self::assertSame(3, $winners[0]['fence']);
        self::assertSame('rejected', $losers[0]['code']);
        self::assertSame('stale', $losers[0]['reason']);

        $row = $this->db->table('trf_reservations')->where('id', $id)->sole();
        self::assertSame('dispatching', $row->state);
        self::assertSame(3, $row->state_version);
        self::assertSame(3, $row->fence);
        self::assertSame($winners[0]['attempt'], $row->dispatch_attempt);

        // Replaying the winner never grants a second send permission.
        $winnerKey = $winners[0]['attempt'] === 'attempt-worker-1' ? 'exec-1' : 'exec-2';
        $winnerId = $this->fixture->identity($query, DispatchReservation::AUTHORIZE, $winnerKey, DispatchReservation::input($query, $id, 2, 2, $winners[0]['attempt']));
        $replay = $dispatch->authorizeDispatch($winnerId, $query, $id, 2, 2, $winners[0]['attempt']);
        self::assertTrue($replay->command->replayed);
        self::assertFalse($replay->dispatchAuthorized);
        self::assertSame([], $this->app->make(VerifyProjections::class)->verify(Fixture::SPACE));
    }

    public function test_z3_abort_before_commit_never_sends_and_double_sweep_releases_200_once(): void
    {
        $this->seedFunding('300', '200');
        $hold = $this->hold('200');
        $id = $hold->reservationId;
        self::assertNotNull($id);

        $query = Fixture::query('A');
        $dispatch = $this->app->make(DispatchReservation::class);
        $reader = $this->app->make(ReadUsage::class);

        // (a) Split-phase host transaction rolls back after executing authorizeDispatch: no send permission, no committed row change.
        $splitId = $this->fixture->identity($query, DispatchReservation::AUTHORIZE, 'auth-split-abort', DispatchReservation::input($query, $id, 1, 1, 'attempt-split'));
        $prepared = $dispatch->prepareAuthorize($splitId, $query, $id, 1, 1, 'attempt-split');
        $this->db->beginTransaction();
        try {
            $inTx = $dispatch->executePreparedDispatch($this->db, $prepared);
            self::assertFalse($inTx->dispatchAuthorized);
            self::assertSame(ReservationState::Dispatching, $inTx->state);
            throw new RuntimeException('host_crash_before_commit');
        } catch (RuntimeException $error) {
            self::assertSame('host_crash_before_commit', $error->getMessage());
            $this->db->rollBack();
        }
        self::assertNull($reader->status($splitId));
        $rowAfterSplit = $this->db->table('trf_reservations')->where('id', $id)->sole();
        self::assertSame('held', $rowAfterSplit->state);
        self::assertSame(1, $rowAfterSplit->state_version);
        self::assertSame(1, $rowAfterSplit->fence);
        self::assertNull($rowAfterSplit->dispatch_attempt);

        // (b) Standalone authorizeDispatch aborted inside PG19 before commit via trigger.
        $table = $this->db->getQueryGrammar()->wrapTable('trf_reservations');
        $this->db->statement("CREATE FUNCTION fail_dispatch_commit() RETURNS trigger LANGUAGE plpgsql AS \$\$ BEGIN IF NEW.state = 'dispatching' THEN RAISE EXCEPTION 'abort before dispatch commit' USING ERRCODE = 'P0001'; END IF; RETURN NEW; END \$\$");
        $this->db->statement("CREATE TRIGGER q04_abort_dispatch BEFORE UPDATE ON $table FOR EACH ROW EXECUTE FUNCTION fail_dispatch_commit()");

        $abortId = $this->fixture->identity($query, DispatchReservation::AUTHORIZE, 'auth-trig-abort', DispatchReservation::input($query, $id, 1, 1, 'attempt-abort'));
        try {
            $dispatch->authorizeDispatch($abortId, $query, $id, 1, 1, 'attempt-abort');
            self::fail('Expected abort before dispatch commit.');
        } catch (QueryException $error) {
            self::assertSame('P0001', $error->errorInfo[0]);
            self::assertStringContainsString('abort before dispatch commit', $error->getMessage());
        } finally {
            $this->db->statement("DROP TRIGGER q04_abort_dispatch ON $table");
            $this->db->statement('DROP FUNCTION fail_dispatch_commit()');
        }

        self::assertNull($reader->status($abortId));
        self::assertSame('held', $this->db->table('trf_reservations')->where('id', $id)->value('state'));
        self::assertNull($this->db->table('trf_reservations')->where('id', $id)->value('dispatch_attempt'));
        self::assertSame('200', $this->db->table('trf_pool_balances')->where('pool_id', $this->pool)->value('held'));

        // Run sweeper twice after lease expiry: 200 are released exactly once.
        $this->forceDeadline($id);
        $sweep = $this->app->make(SweepReservations::class);
        [$expired] = $sweep();
        self::assertSame(ReservationState::Expired, $expired->state);
        self::assertSame(2, $expired->stateVersion);
        self::assertSame(2, $expired->fence);
        self::assertNull($expired->attempt);
        self::assertFalse($expired->dispatchAuthorized);
        self::assertSame([], $sweep());

        self::assertSame('0', $this->db->table('trf_pool_balances')->where('pool_id', $this->pool)->value('held'));
        self::assertSame('0', $this->db->table('trf_grants')->sole()->held);
        self::assertSame('0', $this->db->table('trf_binding_windows')->sole()->held);
        $expireMoves = $this->db->table('trf_movements')->where('kind', 'reservation_expire')->get()->all();
        self::assertCount(1, $expireMoves);
        self::assertSame('-200', $expireMoves[0]->delta_held);
        self::assertSame('200', $reader->remaining($query, $this->meter)['available']);

        // Direct repeat of the same sweep coordinates is an idempotent replay with zero extra movements.
        $repeatSweep = $dispatch->escalateExpiredDispatch(Fixture::SPACE, $id, 1, 1, ReservationState::Held);
        self::assertTrue($repeatSweep->command->replayed);
        self::assertSame(1, $this->db->table('trf_movements')->where('kind', 'reservation_expire')->count());

        // Attempting to authorize dispatch after expiry is rejected at both old and current versions.
        foreach ([[1, 1, 'after-exp-1'], [2, 2, 'after-exp-2']] as [$v, $f, $op]) {
            $postExpId = $this->fixture->identity($query, DispatchReservation::AUTHORIZE, $op, DispatchReservation::input($query, $id, $v, $f, 'attempt-late'));
            $postExp = $dispatch->authorizeDispatch($postExpId, $query, $id, $v, $f, 'attempt-late');
            self::assertSame('stale', $postExp->reason);
            self::assertFalse($postExp->dispatchAuthorized);
        }
        self::assertSame([], $this->app->make(VerifyProjections::class)->verify(Fixture::SPACE));
    }

    public function test_z3_abort_after_commit_pending_reconciliation_and_confirmed_no_effect_release(): void
    {
        $this->seedFunding('300', '150');
        $hold = $this->hold('200');
        $id = $hold->reservationId;
        self::assertNotNull($id);

        $query = Fixture::query('A');
        $dispatch = $this->app->make(DispatchReservation::class);
        $reader = $this->app->make(ReadUsage::class);

        [$worker] = $this->dispatchWorker('send-after', $id, 1, 'attempt-1', pause: 'crash');
        (new Barrier($worker))->awaitLine('/^committed$/');
        $worker->stop(0);

        $authId = $this->fixture->identity($query, DispatchReservation::AUTHORIZE, 'send-after', DispatchReservation::input($query, $id, 1, 1, 'attempt-1'));
        $status = $reader->status($authId);
        self::assertNotNull($status);
        self::assertSame(ReservationState::Dispatching, $status->currentState);
        self::assertSame(2, $status->currentStateVersion);
        self::assertSame(2, $status->currentFence);
        self::assertSame('attempt-1', $status->currentAttempt);
        self::assertFalse($status->dispatchAuthorized);

        // Replay with same key & same attempt -> replayed=true, dispatchAuthorized=false.
        $replay = $dispatch->authorizeDispatch($authId, $query, $id, 1, 1, 'attempt-1');
        self::assertTrue($replay->command->replayed);
        self::assertFalse($replay->dispatchAuthorized);
        self::assertSame('attempt-1', $replay->attempt);

        // Same operation key with a different attempt -> IdempotencyConflict, dispatchAuthorized=false.
        $conflictId = $this->fixture->identity($query, DispatchReservation::AUTHORIZE, 'send-after', DispatchReservation::input($query, $id, 1, 1, 'attempt-2'));
        $conflict = $dispatch->authorizeDispatch($conflictId, $query, $id, 1, 1, 'attempt-2');
        self::assertSame(CommandResultCode::IdempotencyConflict, $conflict->command->resultCode);
        self::assertFalse($conflict->dispatchAuthorized);

        // Different operation key at old (1, 1) and current (2, 2) -> rejected stale, dispatchAuthorized=false.
        foreach ([[1, 1, 'second-old'], [2, 2, 'second-current']] as [$v, $f, $op]) {
            $secondId = $this->fixture->identity($query, DispatchReservation::AUTHORIZE, $op, DispatchReservation::input($query, $id, $v, $f, 'attempt-second'));
            $second = $dispatch->authorizeDispatch($secondId, $query, $id, $v, $f, 'attempt-second');
            self::assertSame('stale', $second->reason);
            self::assertFalse($second->dispatchAuthorized);
        }

        // Sweep twice after lease expires -> pending_reconciliation, 200 (150 included + 50 paid) retained.
        $this->forceDeadline($id);
        $sweep = $this->app->make(SweepReservations::class);
        [$pending] = $sweep();
        self::assertSame(ReservationState::PendingReconciliation, $pending->state);
        self::assertSame(3, $pending->stateVersion);
        self::assertSame(3, $pending->fence);
        self::assertSame('attempt-1', $pending->attempt);
        self::assertFalse($pending->dispatchAuthorized);
        self::assertSame([], $sweep());
        self::assertSame('150', $this->db->table('trf_grants')->sole()->held);
        self::assertSame('150', $this->db->table('trf_binding_windows')->sole()->held);
        self::assertSame('50', $this->db->table('trf_consent_windows')->sole()->held);

        // New dispatch on pending_reconciliation is rejected.
        $lateAuthId = $this->fixture->identity($query, DispatchReservation::AUTHORIZE, 'late-pending', DispatchReservation::input($query, $id, 3, 3, 'attempt-3'));
        self::assertSame('stale', $dispatch->authorizeDispatch($lateAuthId, $query, $id, 3, 3, 'attempt-3')->reason);

        // Missing no-effect evidence authority keeps the hold intact.
        $noEffect = Fixture::ref('receipt', 'confirmed-zero');
        $noAuthReleaseId = $this->fixture->identity($query, DispatchReservation::NO_EFFECT, 'zero-no-auth', DispatchReservation::input($query, $id, 3, 3, 'attempt-1', noEffect: $noEffect));
        self::assertSame('authority_unavailable', $dispatch->release($noAuthReleaseId, $query, $id, 3, 3, 'attempt-1', $noEffect)->reason);
        self::assertSame('150', $this->db->table('trf_grants')->sole()->held);

        // Even with no-effect authority allowed, a mismatched attempt key is rejected.
        $this->fixture->noEffect = true;
        $wrongAttemptReleaseId = $this->fixture->identity($query, DispatchReservation::NO_EFFECT, 'zero-wrong-att', DispatchReservation::input($query, $id, 3, 3, 'attempt-wrong', noEffect: $noEffect));
        self::assertSame('stale', $dispatch->release($wrongAttemptReleaseId, $query, $id, 3, 3, 'attempt-wrong', $noEffect)->reason);
        self::assertSame('150', $this->db->table('trf_grants')->sole()->held);

        // Confirmed no effect for the exact attempt releases 200 exactly once.
        $releaseId = $this->fixture->identity($query, DispatchReservation::NO_EFFECT, 'zero-ok', DispatchReservation::input($query, $id, 3, 3, 'attempt-1', noEffect: $noEffect));
        $released = $dispatch->release($releaseId, $query, $id, 3, 3, 'attempt-1', $noEffect);
        self::assertSame(CommandResultCode::Succeeded, $released->command->resultCode);
        self::assertSame(ReservationState::Released, $released->state);
        self::assertSame(4, $released->stateVersion);
        self::assertSame(4, $released->fence);
        self::assertSame('0', $this->db->table('trf_grants')->sole()->held);
        self::assertSame('0', $this->db->table('trf_binding_windows')->sole()->held);
        self::assertSame('0', $this->db->table('trf_consent_windows')->sole()->held);

        $movesAfterRelease = $this->db->table('trf_movements')->where('kind', 'reservation_release')->count();
        self::assertSame(2, $movesAfterRelease);

        $releaseReplay = $dispatch->release($releaseId, $query, $id, 3, 3, 'attempt-1', $noEffect);
        self::assertTrue($releaseReplay->command->replayed);
        self::assertSame($movesAfterRelease, $this->db->table('trf_movements')->where('kind', 'reservation_release')->count());

        $secondReleaseId = $this->fixture->identity($query, DispatchReservation::NO_EFFECT, 'zero-second', DispatchReservation::input($query, $id, 4, 4, 'attempt-1', noEffect: $noEffect));
        self::assertSame('stale', $dispatch->release($secondReleaseId, $query, $id, 4, 4, 'attempt-1', $noEffect)->reason);
        self::assertSame([], $this->app->make(VerifyProjections::class)->verify(Fixture::SPACE));
    }

    public function test_z3_pending_reconciliation_settles_on_original_fact_and_blocks_subsequent_dispatch_or_release(): void
    {
        $this->seedFunding('300', '150');
        $hold = $this->hold('200');
        $id = $hold->reservationId;
        self::assertNotNull($id);

        $query = Fixture::query('A');
        $dispatch = $this->app->make(DispatchReservation::class);
        $settle = $this->app->make(SettleUsage::class);
        $reader = $this->app->make(ReadUsage::class);

        [$worker] = $this->dispatchWorker('send-settle', $id, 1, 'attempt-1', pause: 'crash');
        (new Barrier($worker))->awaitLine('/^committed$/');
        $worker->stop(0);

        $this->forceDeadline($id);
        $sweep = $this->app->make(SweepReservations::class);
        [$pending] = $sweep();
        self::assertSame(ReservationState::PendingReconciliation, $pending->state);
        self::assertSame([], $sweep());
        self::assertSame('150', $this->db->table('trf_grants')->sole()->held);
        self::assertSame('50', $this->db->table('trf_consent_windows')->sole()->held);

        $at = CommandJournal::now($this->db);
        $wrongFact = new UsageFact(
            Fixture::ref('source', 'worker'),
            'fact-z3-wrong',
            'attempt-other',
            $this->meter,
            'token',
            '180',
            $this->start,
            $at,
            Fixture::ref('evidence', 'external-outcome'),
            workRef: 'reserve',
        );
        $wrongSettleId = $this->fixture->identity($query, SettleUsage::SETTLE, 'settle-wrong', SettleUsage::settleInput($query, $id, $wrongFact));
        self::assertSame('conflict', $settle->settle($wrongSettleId, $query, $id, $wrongFact)->reason);
        self::assertSame('pending_reconciliation', $this->db->table('trf_reservations')->where('id', $id)->value('state'));

        // Confirm original attempt-1 succeeded with actual quantity 180 -> 150 included + 30 billable (20 paid freed).
        $fact = new UsageFact(
            Fixture::ref('source', 'worker'),
            'fact-z3-1',
            'attempt-1',
            $this->meter,
            'token',
            '180',
            $this->start,
            $at,
            Fixture::ref('evidence', 'external-outcome'),
            workRef: 'reserve',
        );
        $settleId = $this->fixture->identity($query, SettleUsage::SETTLE, 'settle-1', SettleUsage::settleInput($query, $id, $fact));
        $settled = $settle->settle($settleId, $query, $id, $fact);
        self::assertSame(CommandResultCode::Succeeded, $settled->command->resultCode);
        self::assertSame('150', $settled->included);
        self::assertSame('30', $settled->billable);

        $authId = $this->fixture->identity($query, DispatchReservation::AUTHORIZE, 'send-settle', DispatchReservation::input($query, $id, 1, 1, 'attempt-1'));
        $status = $reader->status($authId);
        self::assertNotNull($status);
        self::assertSame(ReservationState::Settled, $status->currentState);
        self::assertSame(4, $status->currentStateVersion);
        self::assertSame(4, $status->currentFence);
        self::assertSame('attempt-1', $status->currentAttempt);
        self::assertFalse($status->dispatchAuthorized);

        $this->fixture->noEffect = true;
        $postReleaseId = $this->fixture->identity($query, DispatchReservation::NO_EFFECT, 'release-after-settle', DispatchReservation::input($query, $id, 4, 4, 'attempt-1', noEffect: Fixture::ref('receipt', 'late')));
        self::assertSame('stale', $dispatch->release($postReleaseId, $query, $id, 4, 4, 'attempt-1', Fixture::ref('receipt', 'late'))->reason);
        $postAuthId = $this->fixture->identity($query, DispatchReservation::AUTHORIZE, 'auth-after-settle', DispatchReservation::input($query, $id, 4, 4, 'attempt-2'));
        self::assertSame('stale', $dispatch->authorizeDispatch($postAuthId, $query, $id, 4, 4, 'attempt-2')->reason);

        self::assertSame('0', $this->db->table('trf_grants')->sole()->held);
        self::assertSame('150', $this->db->table('trf_grants')->sole()->used);
        self::assertSame('0', $this->db->table('trf_consent_windows')->sole()->held);
        self::assertSame('30', $this->db->table('trf_consent_windows')->sole()->used);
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

    private function hold(string $quantity): ReservationReceipt
    {
        $query = Fixture::query('A');
        $identity = $this->fixture->identity($query, ReserveUsage::ACTION, 'reserve', ReserveUsage::input($query, $this->meter, $quantity));
        $receipt = $this->app->make(ReserveUsage::class)->reserve($identity, $query, $this->meter, $quantity);
        self::assertSame(CommandResultCode::Succeeded, $receipt->command->resultCode, (string) $receipt->reason);

        return $receipt;
    }

    private function forceDeadline(string $id): void
    {
        $this->db->table('trf_reservations')->where('id', $id)
            ->update(['lease_until' => CatalogStore::timestamp(CommandJournal::now($this->db)->modify('-1 second'))]);
    }

    /** @return array{Process, InputStream, int} */
    private function dispatchWorker(string $key, string $reservationId, int $version, string $attempt, string $pause = '', bool $waitForStart = false): array
    {
        $pipe = new InputStream;
        $worker = new Process([
            PHP_BINARY, dirname(__DIR__).'/Concurrency/q04-dispatch-worker.php',
            $this->schema, 'A', $key, $reservationId, (string) $version, $attempt, $pause,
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
