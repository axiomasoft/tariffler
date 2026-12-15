<?php

declare(strict_types=1);

namespace Tariffler\Quotas\Tests\Concurrency;

use DateTimeImmutable;
use Illuminate\Database\PostgresConnection;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Orchestra\Testbench\TestCase;
use Packman\Plugins\Laravel\PluginsServiceProvider;
use PHPUnit\Framework\Attributes\TestWith;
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
use Tariffler\Core\Enums\DecisionOutcome;
use Tariffler\Core\Enums\FundingMode;
use Tariffler\Core\Enums\OverridePolicy;
use Tariffler\Core\Enums\RuleState;
use Tariffler\Core\Storage\CatalogStore;
use Tariffler\Core\Storage\CommandJournal;
use Tariffler\Core\TarifflerServiceProvider;
use Tariffler\Quotas\Console\SweepReservations;
use Tariffler\Quotas\Data\ReservationReceipt;
use Tariffler\Quotas\Delivery\RecordSourceInput;
use Tariffler\Quotas\Enums\PoolMode;
use Tariffler\Quotas\Enums\ReservationState;
use Tariffler\Quotas\Funding\ConfigureFunding;
use Tariffler\Quotas\Funding\FundingCalendar;
use Tariffler\Quotas\Funding\GrantLedger;
use Tariffler\Quotas\QuotasServiceProvider;
use Tariffler\Quotas\Storage\VerifyProjections;
use Tariffler\Quotas\Tests\Concurrency\ReservationHarness as Fixture;
use Tariffler\Quotas\Tests\Delivery\DeliveryCases;
use Tariffler\Quotas\Tests\Meters\MeterCases;
use Tariffler\Quotas\Tests\Revisions\SplitPhaseCases;
use Tariffler\Quotas\Tests\Revisions\UsageRevisionCases;
use Tariffler\Quotas\Usage\CapacityOccupancy;
use Tariffler\Quotas\Usage\DispatchReservation;
use Tariffler\Quotas\Usage\ReadUsage;
use Tariffler\Quotas\Usage\ReserveUsage;
use Tariffler\Testkit\Barrier;

require_once __DIR__.'/ReservationHarness.php';
require_once __DIR__.'/../Revisions/UsageRevisionCases.php';
require_once __DIR__.'/../Revisions/SplitPhaseCases.php';
require_once __DIR__.'/../Delivery/DeliveryCases.php';
require_once __DIR__.'/../Meters/MeterCases.php';

abstract class ReservationConcurrencyCases extends TestCase
{
    use DeliveryCases, MeterCases, SplitPhaseCases, UsageRevisionCases;

    private PostgresConnection $db;

    private PostgresConnection $direct;

    private Fixture $fixture;

    private string $schema;

    private string $meter;

    private string $poolA;

    private string $poolB;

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
        $this->schema = 'reservations_'.bin2hex(random_bytes(6));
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

    #[TestWith(['300', 'succeeded', '0'])]
    #[TestWith(['0', 'rejected', '200'])]
    public function test_overlapping_reserves_share_the_latest_pool_balance(string $cap, string $outcome, string $free): void
    {
        $this->seedFunding($cap, '1000');
        [$a, $aInput] = $this->worker('A', 'reserve-a', ReserveUsage::ACTION, $this->meter, '800', 'pause');
        (new Barrier($a))->awaitLine('/^holding$/');
        [$b, , $bPid] = $this->worker('B', 'reserve-b', ReserveUsage::ACTION, $this->meter, '500');
        $this->awaitLock($b, $bPid, 'trf_pools');
        $aInput->write("commit\n");
        $aInput->close();
        $resultA = $this->workerResult($a);
        $resultB = $this->workerResult($b);

        self::assertSame('800', $resultA['body']['included_max']);
        self::assertSame($outcome, $resultB['code']);
        self::assertFalse($resultB['send']);
        $remaining = $this->app->make(ReadUsage::class)->remaining(Fixture::query('B'), $this->meter);
        self::assertSame($free, $remaining['available']);
        if ($cap === '300') {
            self::assertSame('200', $resultB['body']['included_max']);
            self::assertSame('300', $resultB['body']['billable_max']);
            self::assertSame('300', $this->db->table('trf_consent_windows')->sole()->held);
            self::assertSame(2, $this->db->table('trf_reservation_parts')->where('reservation_id', $resultB['id'])->count());
            self::assertSame(2, $this->db->table('trf_window_work')->count());
            $snapshot = $this->db->table('trf_decision_snapshots')->where('id', $resultB['body']['snapshot_id'])->sole();
            $data = CanonicalJson::decodeStoredObject($snapshot->body);
            self::assertSame('200', $data->included_max);
            self::assertSame('300', $data->billable_max);
            self::assertSame('M1', $data->commercial_mapping->billingAccountRef->external_id);
            self::assertSame('token-v1', $data->commercial_mapping->priceRef->external_id);
            self::assertSame('period', $data->commercial_mapping->periodRef);
        } else {
            self::assertSame('consent_cap_exceeded', $resultB['body']['reason']);
            self::assertNull($resultB['id']);
            self::assertSame(1, $this->db->table('trf_reservation_parts')->count());
            self::assertSame(1, $this->db->table('trf_window_work')->count());
            self::assertSame('0', $this->db->table('trf_consent_windows')->sole()->held);
        }
        $this->assertOrder($resultB['locks'], ['trf_spaces', 'trf_authority_heads', 'trf_stream_windows', 'trf_pool_balances',
            'trf_grants', 'trf_binding_windows', 'trf_consent_windows']);
    }

    public function test_different_pools_serialize_on_the_shared_consent_window(): void
    {
        $this->seedFunding('300', '0', separatePools: true);
        [$a, $aInput] = $this->worker('A', 'paid-a', ReserveUsage::ACTION, $this->meter, '200', 'pause');
        (new Barrier($a))->awaitLine('/^holding$/');
        [$b, , $bPid] = $this->worker('B', 'paid-b', ReserveUsage::ACTION, $this->meter, '200');
        $this->awaitLock($b, $bPid, 'trf_consent_windows');
        self::assertNotSame($this->poolA, $this->poolB);
        $aInput->write("commit\n");
        $aInput->close();

        self::assertSame('200', $this->workerResult($a)['body']['billable_max']);
        self::assertSame('consent_cap_exceeded', $this->workerResult($b)['body']['reason']);
        self::assertSame('200', $this->db->table('trf_consent_windows')->sole()->held);
        self::assertSame(1, $this->db->table('trf_reservations')->count());
    }

    public function test_crash_after_commit_retains_hold_and_attempt_until_verified_no_effect(): void
    {
        $this->seedFunding('300', '150');
        $hold = $this->hold('200');
        $id = $hold->reservationId;
        [$worker] = $this->worker('A', 'send', DispatchReservation::AUTHORIZE, $id, '1', 'crash');
        (new Barrier($worker))->awaitLine('/^committed$/');
        $worker->stop(0);
        $query = Fixture::query('A');
        $input = DispatchReservation::input($query, $id, 1, 1, 'attempt-1');
        $identity = $this->fixture->identity($query, DispatchReservation::AUTHORIZE, 'send', $input);
        $reader = $this->app->make(ReadUsage::class);
        self::assertSame(ReservationState::Dispatching, $reader->status($identity)->currentState);
        $dispatch = $this->app->make(DispatchReservation::class);
        $replay = $dispatch->authorizeDispatch($identity, $query, $id, 1, 1, 'attempt-1');
        self::assertTrue($replay->command->replayed);
        self::assertFalse($replay->dispatchAuthorized);
        $second = $this->fixture->identity($query, DispatchReservation::AUTHORIZE, 'other-worker', $input);
        self::assertSame('stale', $dispatch->authorizeDispatch($second, $query, $id, 1, 1, 'attempt-1')->reason);
        $this->forceDeadline($id);
        $sweep = $this->app->make(SweepReservations::class);
        [$pending] = $sweep();
        self::assertSame(ReservationState::PendingReconciliation, $pending->state);
        self::assertSame('attempt-1', $pending->attempt);
        self::assertSame(3, $pending->stateVersion);
        self::assertSame([], $sweep());
        self::assertSame('150', $this->db->table('trf_grants')->sole()->held);
        self::assertSame('150', $this->db->table('trf_binding_windows')->sole()->held);
        self::assertSame('50', $this->db->table('trf_consent_windows')->sole()->held);
        $status = $reader->status($identity);
        self::assertSame(ReservationState::PendingReconciliation, $status->currentState);
        self::assertFalse($status->dispatchAuthorized);
        self::assertSame(3, $status->currentFence);
        self::assertSame(3, $status->currentStateVersion);
        self::assertSame('attempt-1', $status->currentAttempt);

        $noEffect = Fixture::ref('receipt', 'confirmed-zero');
        $release = $this->fixture->identity($query, DispatchReservation::NO_EFFECT, 'zero',
            DispatchReservation::input($query, $id, 3, 3, 'attempt-1', noEffect: $noEffect));
        self::assertSame('authority_unavailable', $dispatch->release($release, $query, $id, 3, 3, 'attempt-1', $noEffect)->reason);
        self::assertSame('150', $this->db->table('trf_grants')->sole()->held);
        [$collector] = $this->worker('A', 'zero', DispatchReservation::NO_EFFECT, $id, (string) $status->currentStateVersion);
        $released = $this->workerResult($collector);
        self::assertSame(ReservationState::Released->value, $released['body']['state']);
        $this->assertOrder($released['locks'], ['trf_spaces', 'trf_authority_heads', 'trf_stream_windows', 'trf_reservations',
            'trf_pool_balances', 'trf_grants', 'trf_binding_windows', 'trf_consent_windows']);
        self::assertSame('0', $this->db->table('trf_grants')->sole()->held);
        self::assertSame('0', $this->db->table('trf_pool_balances')->sole()->held);
        self::assertSame('0', $this->db->table('trf_binding_windows')->sole()->held);
        self::assertSame('0', $this->db->table('trf_consent_windows')->sole()->held);
    }

    public function test_expired_held_returns_to_the_original_grant_and_renew_rejects_a_stale_scan(): void
    {
        $this->seedFunding('300', '200');
        $hold = $this->hold('200');
        $query = Fixture::query('A');
        $dispatch = $this->app->make(DispatchReservation::class);
        $newLease = $hold->leaseUntil->modify('+10 seconds');
        $renew = $this->fixture->identity($query, DispatchReservation::RENEW, 'renew',
            DispatchReservation::input($query, $hold->reservationId, 1, 1, leaseUntil: $newLease));
        $renewed = $dispatch->renew($renew, $query, $hold->reservationId, 1, 1, $newLease);
        self::assertSame(2, $renewed->fence);
        self::assertSame('stale', $dispatch->escalateExpiredDispatch(Fixture::SPACE, $hold->reservationId, 1, 1, ReservationState::Held)->reason);
        self::assertSame('lease_not_due', $dispatch->escalateExpiredDispatch(Fixture::SPACE, $hold->reservationId, 2, 2, ReservationState::Held)->reason);
        $this->db->table('trf_grants')->update(['expires_at' => CatalogStore::timestamp(CommandJournal::now($this->db))]);
        $this->forceDeadline($hold->reservationId);
        $lateRenew = $this->fixture->identity($query, DispatchReservation::RENEW, 'late-renew',
            DispatchReservation::input($query, $hold->reservationId, 2, 2, leaseUntil: $newLease));
        self::assertSame('stale', $dispatch->renew($lateRenew, $query, $hold->reservationId, 2, 2, $newLease)->reason);
        [$expired] = ($this->app->make(SweepReservations::class))();
        self::assertSame(ReservationState::Expired, $expired->state);
        self::assertSame('0', $this->db->table('trf_grants')->sole()->held);
        self::assertSame('200', $this->db->table('trf_grants')->sole()->expired);
        self::assertSame('200', $this->db->table('trf_pool_balances')->sole()->expired);
        self::assertSame('200', $this->db->table('trf_movements')->where('kind', 'reservation_expire')->sole()->delta_expired);
    }

    public function test_route_version_mismatch_does_not_consume_any_part_of_a_paid_request(): void
    {
        $this->seedFunding('300', '200');
        $this->fixture->routeVersion = 'wrong';
        $hold = $this->hold('500');
        self::assertSame('billing_route_unqualified', $hold->reason);
        self::assertSame('0', $this->db->table('trf_grants')->sole()->held);
        self::assertSame(0, $this->db->table('trf_reservations')->count());
        self::assertSame(0, $this->db->table('trf_binding_windows')->count());
    }

    public function test_missing_pool_binding_is_unresolved_before_recording_work(): void
    {
        $this->seedFunding('300', '200');
        $this->db->transaction(function (): void {
            $bindings = $this->db->table('trf_pool_bindings')->where('binding_key', 'bind-A');
            $this->db->table('trf_pool_binding_pools')->whereIn('binding_id', (clone $bindings)->select('id'))->delete();
            $bindings->delete();
        });
        $rejected = $this->hold('200');
        self::assertSame(DecisionOutcome::Unresolved, $rejected->outcome);
        self::assertSame('missing_pool_binding', $rejected->reason);
        self::assertSame(0, $this->db->table('trf_window_work')->count());
    }

    public function test_unqualified_future_consent_revision_preserves_the_current_route(): void
    {
        $this->seedFunding('300', '0');
        $payer = Fixture::ref('payer', 'M1');
        $future = CommandJournal::now($this->db)->modify('+1 hour');
        $args = ['bucket', Fixture::ref('basis', 'M1'), $payer, $payer, Fixture::ref('agreement', 'M1'), '2',
            Fixture::ref('component', 'overage'), $this->meter, 'token', '300', $this->calendar,
            'postpaid', Fixture::ref('evidence', 'amendment'), str_repeat('c', 64), $future];
        $proof = $this->proof(ConfigureFunding::SET_CONSENT, 'M1', 'future-consent', ConfigureFunding::consentInput(...$args), 1);
        $result = $this->app->make(ConfigureFunding::class)->setConsent($proof, 1, ...$args);
        self::assertSame(CommandResultCode::Succeeded, $result->resultCode);
        self::assertSame('50', $this->hold('50')->billableMax);
        self::assertNull($this->db->table('trf_consents')->where('id', $result->resultRef)->value('price_ref'));
    }

    public function test_release_loses_to_a_committed_settlement_cas_on_the_same_row(): void
    {
        $this->seedFunding('300', '200');
        $hold = $this->hold('200');
        $query = Fixture::query('A');
        $id = $hold->reservationId;
        $dispatch = $this->app->make(DispatchReservation::class);
        $send = $this->fixture->identity($query, DispatchReservation::AUTHORIZE, 'send',
            DispatchReservation::input($query, $id, 1, 1, 'attempt-1'));
        self::assertTrue($dispatch->authorizeDispatch($send, $query, $id, 1, 1, 'attempt-1')->dispatchAuthorized);

        // E3.3 owns settlement. Model only its competing terminal CAS under the D6 row lock.
        $this->db->beginTransaction();
        $this->db->table('trf_stream_windows')->orderBy('id')->lock('for share')->get();
        $row = $this->db->table('trf_reservations')->where('id', $id);
        $row->lock('for no key update')->first();
        self::assertSame(1, (clone $row)->where(['state' => 'dispatching', 'fence' => 2, 'state_version' => 2])
            ->update(['state' => 'settled', 'fence' => 3, 'state_version' => 3]));
        [$release, , $pid] = $this->worker('A', 'release', DispatchReservation::NO_EFFECT, $id, '2');
        $this->awaitLock($release, $pid, 'trf_reservations');
        $this->db->commit();
        $result = $this->workerResult($release);
        self::assertSame('stale', $result['body']['reason']);
        self::assertSame('settled', $row->value('state'));
        self::assertSame(0, $this->db->table('trf_movements')->where('kind', 'reservation_release')->count());
        $this->assertOrder($result['locks'], ['trf_stream_windows', 'trf_reservations']);
    }

    public function test_capacity_holds_compete_for_one_limit_and_only_the_holder_can_release_once(): void
    {
        $this->seedFunding('0', '0');
        $args = [Fixture::ref('owner', 'rack'), $this->meter, PoolMode::Capacity, $this->calendar, '5'];
        $pool = $this->app->make(ConfigureFunding::class)->registerPool(
            $this->proof(ConfigureFunding::REGISTER_POOL, 'rack', 'pool-rack', ConfigureFunding::poolInput(...$args)), ...$args)->resultRef;
        $workers = [];
        for ($i = 0; $i < 10; $i++) {
            $workers[$i] = $this->worker("holder-$i", "hold-$i", CapacityOccupancy::RESERVE, $pool, '1', waitForStart: true);
        }
        self::assertCount(10, array_unique(array_column($workers, 2)));
        $this->db->beginTransaction();
        try {
            $this->db->table('trf_pools')->where('id', $pool)->lock('for no key update')->sole();
            foreach ($workers as [$worker, $pipe]) {
                $pipe->write("run\n");
                $pipe->close();
                $worker->isRunning();
            }
            foreach ($workers as [$worker, , $pid]) {
                $this->awaitLock($worker, $pid, 'trf_pools');
            }
        } finally {
            $this->db->rollBack();
        }
        $held = [];
        foreach ($workers as $i => [$worker]) {
            $result = $this->workerResult($worker);
            if ($result['code'] === 'succeeded') {
                $held[$i] = $result['id'];
            } else {
                self::assertSame('capacity_exhausted', $result['body']['reason']);
            }
        }
        self::assertCount(5, $held);
        $owner = array_key_first($held);
        $query = Fixture::query("holder-$owner");
        $holdId = $held[$owner];
        $service = $this->app->make(CapacityOccupancy::class);
        $key = $this->fixture->identity($query, CapacityOccupancy::RESERVE, "hold-$owner", CapacityOccupancy::reserveInput($pool, $query->actor, '1'));
        self::assertSame($holdId, $service->reserveCapacity($key, $pool, $query->actor, '1')->holdId);
        $release = function ($subject, string $op, int $version = 1) use ($pool, $service, $holdId) {
            $key = $this->fixture->identity($subject, CapacityOccupancy::RELEASE, $op, CapacityOccupancy::releaseInput($pool, $subject->actor, $holdId, $version));

            return $service->releaseCapacity($key, $pool, $subject->actor, $holdId, $version);
        };
        self::assertSame(CommandResultCode::Rejected, $release(Fixture::query('foreign'), 'other')->command->resultCode);
        self::assertSame(CommandResultCode::Rejected, $release($query, 'bad-version', 2)->command->resultCode);
        self::assertSame('5', $this->db->table('trf_pool_balances')->where('pool_id', $pool)->value('used'));
        self::assertSame(2, $release($query, 'release')->version);
        self::assertTrue($release($query, 'release')->command->replayed);
        self::assertSame(CommandResultCode::Rejected, $release($query, 'again', 2)->command->resultCode);
        self::assertSame('4', $this->db->table('trf_pool_balances')->where('pool_id', $pool)->value('used'));
        self::assertSame([], $this->app->make(VerifyProjections::class)->verify(Fixture::SPACE));
    }

    private function seedFunding(string $cap, string $initial, bool $separatePools = false, ?string $deliveryWindow = null): void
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
        $this->poolA = $this->pool('A', $initial);
        $this->poolB = $separatePools ? $this->pool('B', $initial) : $this->poolA;

        $basis = Fixture::ref('basis', 'M1');
        $payer = Fixture::ref('payer', 'M1');
        $evidence = Fixture::ref('evidence', 'agreement');
        $funding = $this->app->make(ConfigureFunding::class);
        foreach (['A' => $this->poolA, 'B' => $this->poolB] as $school => $pool) {
            $subject = Fixture::query($school)->beneficiary;
            $key = 'assign-'.$school;
            $input = AssignPlan::input($draft, $subject, $this->start, null, $evidence, slot: $school,
                fundingMode: FundingMode::Direct, includedBasis: $basis, overageBasis: $basis, payer: $payer);
            $assigned = $this->app->make(AssignPlan::class)->assign(
                Fixture::SPACE, $school, $draft, $subject, $this->start, null, 0, $key,
                $this->proof(AssignPlan::ACTION, $school, $key, $input), $evidence,
                slot: $school, fundingMode: FundingMode::Direct, includedBasis: $basis, overageBasis: $basis, payer: $payer,
            );
            self::assertNull($assigned->rejection);
            $bind = [$assigned->resultRef, $basis, 'direct', $subject, $this->meter, $pool, $this->start, null, $school, '1000', $this->calendar];
            $key = 'bind-'.$school;
            $bound = $funding->bindPool($this->proof(ConfigureFunding::BIND_POOL, $key, $key, ConfigureFunding::bindingInput(...$bind)), 0, ...$bind);
            self::assertSame(CommandResultCode::Succeeded, $bound->resultCode);
            $this->seedHead('subject', $subject->key());
        }
        $this->seedHead('stream', AuthorityHeads::STREAM_SCOPE_KEY);
        $consent = ['bucket', $basis, $payer, $payer, Fixture::ref('agreement', 'M1'), '1', Fixture::ref('component', 'overage'),
            $this->meter, 'token', $cap, $this->calendar, 'postpaid', $evidence, str_repeat('b', 64), $this->start, null,
            Fixture::ref('price', 'token-v1'), 'v1'];
        $result = $funding->setConsent($this->proof(ConfigureFunding::SET_CONSENT, 'M1', 'consent', ConfigureFunding::consentInput(...$consent)), 0, ...$consent);
        self::assertSame(CommandResultCode::Succeeded, $result->resultCode);
        if ($deliveryWindow !== null) {
            $this->app->make(RecordSourceInput::class)->registerWindow(
                Fixture::SPACE, $deliveryWindow, 'M1', 'period', $this->start, $this->start->modify('+3 days'),
                [$basis], ['worker/period' => Fixture::ref('source', 'worker')],
                Fixture::ref('seller', 'seller'), 'test', Fixture::ref('source', 'billium'),
            );

            return;
        }
        $this->db->table('trf_stream_windows')->insert([
            'space_id' => Fixture::SPACE, 'id' => (string) Str::uuid(), 'export_partition' => 'M1', 'period_ref' => 'period',
            'starts_at' => CatalogStore::timestamp($this->start), 'ends_at' => CatalogStore::timestamp($this->start->modify('+3 days')),
            'basis_refs' => CanonicalJson::encode([$basis]),
        ]);
    }

    private function pool(string $label, string $initial): string
    {
        $owner = Fixture::ref('owner', $label);
        $args = [$owner, $this->meter, PoolMode::FiniteGrants, $this->calendar];
        $key = 'pool-'.$label;
        $receipt = $this->app->make(ConfigureFunding::class)->registerPool(
            $this->proof(ConfigureFunding::REGISTER_POOL, $key, $key, ConfigureFunding::poolInput(...$args)), ...$args,
        );
        self::assertSame(CommandResultCode::Succeeded, $receipt->resultCode);
        $pool = $receipt->resultRef;
        if ($initial !== '0') {
            $args = ['initial', $owner, '1', $initial, $this->start, null, Fixture::ref('evidence', 'grant')];
            $grant = $this->app->make(GrantLedger::class)->issueGrant(
                $this->proof(GrantLedger::ISSUE_GRANT, $pool, 'grant-'.$label, GrantLedger::issueInput(...$args)), ...$args,
            );
            self::assertSame(CommandResultCode::Succeeded, $grant->resultCode);
        }

        return $pool;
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

        return $this->app->make(ReserveUsage::class)->reserve($identity, $query, $this->meter, $quantity);
    }

    private function forceDeadline(string $id): void
    {
        $this->db->table('trf_reservations')->where('id', $id)
            ->update(['lease_until' => CatalogStore::timestamp(CommandJournal::now($this->db)->modify('-1 second'))]);
    }

    /** @return array{Process, InputStream, int} */
    private function worker(string $school, string $key, string $action, string $target, string $value, string $pause = '', bool $waitForStart = false): array
    {
        $pipe = new InputStream;
        $worker = new Process([
            PHP_BINARY, __DIR__.'/reservation-worker.php', $this->schema, $school, $key, $action, $target, $value, $pause,
        ], input: $pipe, timeout: $waitForStart ? 60 : 15);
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

    private function workerResult(Process $worker): array
    {
        self::assertSame(0, $worker->wait(), $worker->getOutput().$worker->getErrorOutput());
        $lines = explode("\n", trim($worker->getOutput()));

        return json_decode(end($lines), true, flags: JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
    }

    private function assertOrder(array $sql, array $tables): void
    {
        $position = -1;
        foreach ($tables as $table) {
            $target = $table === 'pg_advisory_xact_lock' ? $table : '"'.Fixture::PREFIX.$table.'"';
            $matches = array_keys(array_filter($sql, static fn (string $statement): bool => str_contains($statement, $target)));
            self::assertNotEmpty($matches, implode("\n", $sql));
            self::assertGreaterThan($position, $matches[0], implode("\n", $sql));
            $position = $matches[0];
        }
    }
}
