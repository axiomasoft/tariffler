<?php

declare(strict_types=1);

namespace Tariffler\Tests\Postgres;

use DateTimeImmutable;
use Illuminate\Database\PostgresConnection;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Orchestra\Testbench\TestCase;
use Packman\Plugins\Laravel\PluginsServiceProvider;
use Tariffler\Core\Access\AuthorityHeads;
use Tariffler\Core\Catalog\AssignPlan;
use Tariffler\Core\Catalog\BuiltinFeatureEvaluator;
use Tariffler\Core\Catalog\PublishPlanVersion;
use Tariffler\Core\Contracts\AuthorityVerifier;
use Tariffler\Core\Data\AccessQuery;
use Tariffler\Core\Data\AdminProof;
use Tariffler\Core\Data\AuthorityEvidence;
use Tariffler\Core\Data\AuthorityProof;
use Tariffler\Core\Data\CanonicalJson;
use Tariffler\Core\Data\CommandIdentity;
use Tariffler\Core\Data\Ref;
use Tariffler\Core\Database\CentralConnection;
use Tariffler\Core\Enums\CommandResultCode;
use Tariffler\Core\Enums\EvidenceOutcome;
use Tariffler\Core\Enums\FundingMode;
use Tariffler\Core\Enums\OverridePolicy;
use Tariffler\Core\Enums\RuleState;
use Tariffler\Core\Storage\CatalogStore;
use Tariffler\Core\Storage\CommandJournal;
use Tariffler\Core\TarifflerServiceProvider;
use Tariffler\Quotas\Data\UsageFact;
use Tariffler\Quotas\Enums\PoolMode;
use Tariffler\Quotas\Funding\ConfigureFunding;
use Tariffler\Quotas\Funding\FundingCalendar;
use Tariffler\Quotas\Funding\GrantLedger;
use Tariffler\Quotas\QuotasServiceProvider;
use Tariffler\Quotas\Storage\VerifyProjections;
use Tariffler\Quotas\Usage\DispatchReservation;
use Tariffler\Quotas\Usage\ReserveUsage;
use Tariffler\Quotas\Usage\SettleUsage;
use Throwable;

/**
 * 20-connection pcntl PG chaos test verifying D6 8-level total physical lock order
 * yields 0 SQLSTATE 40P01 deadlocks and 0 negative balances under concurrent
 * multi-pool spillover reservations, commits, and partial refund freezes.
 */
final class D6DeadlockChaosPostgresTest extends TestCase
{
    private const string SPACE = 'd6000000-0000-4000-8000-000000000001';

    private const string PREFIX = 'd6_';

    private const int WORKERS = 20;

    private string $schema;

    private PostgresConnection $db;

    private DateTimeImmutable $start;

    private FundingCalendar $calendar;

    /** @var array<string, string> */
    private array $operationDigests = [];

    protected function getPackageProviders($app): array
    {
        return [PluginsServiceProvider::class, TarifflerServiceProvider::class, QuotasServiceProvider::class];
    }

    protected function setUp(): void
    {
        parent::setUp();
        self::assertTrue(function_exists('pcntl_fork'), 'ext-pcntl is required for the 20-connection D6 chaos test.');
        $this->schema = 'd6_chaos_'.bin2hex(random_bytes(6));
        DB::connection('pgsql')->statement("CREATE SCHEMA $this->schema");
        DB::connection('pgsql')->statement('CREATE EXTENSION IF NOT EXISTS btree_gist WITH SCHEMA public');
        DB::purge('pgsql');
        $postgres = Config::array('database.connections.pgsql');
        Config::set('database.connections.pgsql', array_replace($postgres, [
            'search_path' => [$this->schema, 'public'],
            'prefix' => self::PREFIX,
            'direct' => ['host' => $postgres['host']],
        ]));
        Config::set('tariffler.connection', null);
        Config::set('tariffler.lock_timeout_ms', 5000);
        Config::set('tariffler.retry.max_attempts', 1);
        Config::set('tariffler.authority.require_proof_for_read', false);
        Config::set('database.default', 'sqlite');
        $this->db = CentralConnection::database();
        self::assertSame(0, Artisan::call('migrate', ['--database' => 'pgsql::direct', '--force' => true]), Artisan::output());
        $this->start = CommandJournal::now($this->db)->modify('-1 day');
        $this->calendar = new FundingCalendar(new Ref('commerce', 'calendar', 'utc'), 'v1', 'UTC');
        $this->db->table('trf_spaces')->insert([
            'id' => self::SPACE, 'seller_namespace' => 'commerce', 'seller_type' => 'seller',
            'seller_external_id' => 'seller-d6', 'environment' => 'test', 'namespace' => 'acme', 'space_key' => 'chaos',
        ]);
    }

    protected function tearDown(): void
    {
        try {
            if (isset($this->db)) {
                while ($this->db->transactionLevel() > 0) {
                    $this->db->rollBack();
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

    public function test_twenty_pcntl_workers_behind_barrier_produce_zero_deadlocks_and_zero_negative_balances(): void
    {
        $this->bindChaosAuthority();
        $planId = (string) Str::uuid();
        $featureId = (string) Str::uuid();
        $this->db->table('trf_plans')->insert(['space_id' => self::SPACE, 'id' => $planId, 'plan_key' => 'chaos', 'family_key' => 'core', 'title' => 'Chaos']);
        $this->db->table('trf_features')->insert([
            'space_id' => self::SPACE, 'id' => $featureId, 'feature_key' => 'tokens', 'definition_version' => 1,
            'kind' => 'metered', 'requires_context' => false, 'handler_id' => BuiltinFeatureEvaluator::ID, 'handler_version' => '1',
            'config_schema_ref' => (new Ref('commerce', 'schema', 'v1'))->key(), 'config_schema_version' => '1',
        ]);
        $draft = $this->app->make(CatalogStore::class)->createDraft(self::SPACE, $planId, 1, terms: [
            'tokens' => ['featureId' => $featureId, 'ruleState' => RuleState::Unlimited, 'overridePolicy' => OverridePolicy::Forbidden],
        ]);
        $pub = $this->app->make(PublishPlanVersion::class);
        $pubResult = $pub->publish(self::SPACE, $draft, 2, 'pub', $this->proof(PublishPlanVersion::ACTION, $draft, 'pub', $pub->input(self::SPACE, $draft), 2));
        self::assertNull($pubResult->rejection);

        $meter = (string) Str::uuid();
        $this->db->table('trf_meters')->insert([
            'space_id' => self::SPACE, 'id' => $meter, 'meter_key' => 'token', 'version' => 'v1', 'unit' => 'token',
            'scale' => 0, 'aggregation' => 'additive', 'dimension_schema' => '{}', 'handler_id' => 'tokens',
            'handler_version' => 'v1', 'digest' => str_repeat('a', 64),
        ]);
        $funding = $this->app->make(ConfigureFunding::class);
        $ledger = $this->app->make(GrantLedger::class);
        $poolA = $funding->registerPool(
            $this->proof(ConfigureFunding::REGISTER_POOL, 'poolA', 'poolA', ConfigureFunding::poolInput(new Ref('acme', 'owner', 'a'), $meter, PoolMode::FiniteGrants, $this->calendar)),
            new Ref('acme', 'owner', 'a'), $meter, PoolMode::FiniteGrants, $this->calendar,
        )->resultRef;
        $poolB = $funding->registerPool(
            $this->proof(ConfigureFunding::REGISTER_POOL, 'poolB', 'poolB', ConfigureFunding::poolInput(new Ref('acme', 'owner', 'b'), $meter, PoolMode::FiniteGrants, $this->calendar)),
            new Ref('acme', 'owner', 'b'), $meter, PoolMode::FiniteGrants, $this->calendar,
        )->resultRef;

        $gA1 = $ledger->issueGrant($this->proof(GrantLedger::ISSUE_GRANT, $poolA, 'gA1', GrantLedger::issueInput('gA1', new Ref('acme', 'owner', 'a'), 'v1', '5000', $this->start, $this->start->modify('+10 days'), new Ref('commerce', 'ev', 'gA1'))),
            'gA1', new Ref('acme', 'owner', 'a'), 'v1', '5000', $this->start, $this->start->modify('+10 days'), new Ref('commerce', 'ev', 'gA1'))->resultRef;
        $gB1 = $ledger->issueGrant($this->proof(GrantLedger::ISSUE_GRANT, $poolB, 'gB1', GrantLedger::issueInput('gB1', new Ref('acme', 'owner', 'b'), 'v1', '5000', $this->start, $this->start->modify('+10 days'), new Ref('commerce', 'ev', 'gB1'))),
            'gB1', new Ref('acme', 'owner', 'b'), 'v1', '5000', $this->start, $this->start->modify('+10 days'), new Ref('commerce', 'ev', 'gB1'))->resultRef;

        $basis = new Ref('commerce', 'included-basis', 'plan');
        $evidence = new Ref('commerce', 'evidence', 'sub');
        $this->db->table('trf_stream_windows')->insert([
            'space_id' => self::SPACE, 'id' => (string) Str::uuid(), 'export_partition' => 'main', 'period_ref' => 'p1',
            'starts_at' => CatalogStore::timestamp($this->start), 'ends_at' => CatalogStore::timestamp($this->start->modify('+5 days')),
            'basis_refs' => CanonicalJson::encode([$basis]),
        ]);
        $this->db->table('trf_authority_heads')->insert([
            'space_id' => self::SPACE, 'authority_ref' => (new Ref('commerce', 'authority', 'id'))->key(),
            'stream_scope_ref' => (new Ref('commerce', 'stream', 'main'))->key(), 'head_kind' => 'stream',
            'scope_key' => AuthorityHeads::STREAM_SCOPE_KEY, 'epoch' => 1, 'observed_through' => 1,
            'proof_policy_version' => '1', 'blocked' => false, 'stream_gap' => false,
        ]);

        // Two subjects with OPPOSITE spillover priority orders ([poolA, poolB] vs [poolB, poolA]).
        foreach (['sub-ab' => [$poolA, $poolB], 'sub-ba' => [$poolB, $poolA]] as $name => [$firstPool, $secondPool]) {
            $subject = new Ref('acme', 'workspace', $name);
            $assignInput = AssignPlan::input($draft, $subject, $this->start, null, $evidence, slot: $name, fundingMode: FundingMode::Direct, includedBasis: $basis);
            $assigned = $this->app->make(AssignPlan::class)->assign(
                self::SPACE, $name, $draft, $subject, $this->start, null, 0, 'a-'.$name,
                $this->proof(AssignPlan::ACTION, $name, 'a-'.$name, $assignInput), $evidence,
                slot: $name, fundingMode: FundingMode::Direct, includedBasis: $basis,
            );
            $bind = [$assigned->resultRef, $basis, 'direct', $subject, $meter, $firstPool, $this->start, null, null, null, null, [$secondPool]];
            $funding->bindPool($this->proof(ConfigureFunding::BIND_POOL, 'b-'.$name, 'b-'.$name, ConfigureFunding::bindingInput(...$bind)), 0, ...$bind);
            $this->db->table('trf_authority_heads')->insert([
                'space_id' => self::SPACE, 'authority_ref' => (new Ref('commerce', 'authority', 'id'))->key(),
                'stream_scope_ref' => (new Ref('commerce', 'stream', 'main'))->key(), 'head_kind' => 'subject',
                'scope_key' => $subject->key(), 'epoch' => 1, 'observed_through' => 1,
                'proof_policy_version' => '1', 'blocked' => false, 'stream_gap' => false,
            ]);
        }

        // Disconnect all DB connections before pcntl_fork() so children open independent PG sockets.
        DB::purge('pgsql');
        DB::purge('pgsql::direct');

        $readySockets = [];
        $resultSockets = [];
        $pids = [];
        [$goRead, $goWrite] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);

        for ($workerIdx = 0; $workerIdx < self::WORKERS; $workerIdx++) {
            [$rRead, $rWrite] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
            [$resRead, $resWrite] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
            $pid = pcntl_fork();
            self::assertNotSame(-1, $pid);
            if ($pid === 0) {
                fclose($goWrite);
                fclose($rRead);
                fclose($resRead);
                foreach ($readySockets as $s) {
                    fclose($s);
                }
                foreach ($resultSockets as $s) {
                    fclose($s);
                }

                $report = $this->runChaosWorker($workerIdx, $meter, $poolA, $poolB, $gA1, $gB1, $rWrite, $goRead);
                fwrite($resWrite, json_encode($report, JSON_THROW_ON_ERROR));
                fclose($resWrite);
                fclose($goRead);
                posix_kill(posix_getpid(), SIGKILL);
                exit(0);
            }
            fclose($rWrite);
            fclose($resWrite);
            $readySockets[] = $rRead;
            $resultSockets[] = $resRead;
            $pids[] = $pid;
        }
        fclose($goRead);

        // Wait for all 20 workers to establish independent PG connections and reach the barrier.
        foreach ($readySockets as $rRead) {
            $line = fgets($rRead);
            self::assertSame("ready\n", $line);
            fclose($rRead);
        }
        // Release the synchronized barrier for all 20 workers simultaneously.
        fclose($goWrite);

        $deadlocks = 0;
        $errors = [];
        $reserveSucceeded = 0;
        $commitSucceeded = 0;
        $freezeSucceeded = 0;
        $backendPids = [];
        foreach ($pids as $idx => $pid) {
            pcntl_waitpid($pid, $status);
            $raw = stream_get_contents($resultSockets[$idx]);
            fclose($resultSockets[$idx]);
            self::assertIsString($raw);
            self::assertNotSame('', $raw, "Worker $idx returned empty output.");
            /** @var array{backend_pid: int, deadlocks: int, reserve_succeeded: int, commit_succeeded: int, freeze_succeeded: int, errors: list<string>} $report */
            $report = json_decode($raw, true, flags: JSON_THROW_ON_ERROR);
            $deadlocks += $report['deadlocks'];
            $reserveSucceeded += $report['reserve_succeeded'];
            $commitSucceeded += $report['commit_succeeded'];
            $freezeSucceeded += $report['freeze_succeeded'];
            $backendPids[] = $report['backend_pid'];
            array_push($errors, ...$report['errors']);
        }

        $this->db = CentralConnection::database();
        self::assertCount(self::WORKERS, array_unique($backendPids));
        self::assertSame(0, $deadlocks, 'Deadlocks observed: '.implode('; ', $errors));
        self::assertSame([], $errors, 'Unexpected worker errors.');
        self::assertGreaterThan(0, $reserveSucceeded);
        self::assertGreaterThan(0, $commitSucceeded);
        self::assertGreaterThan(0, $freezeSucceeded);

        foreach ($this->db->table('trf_pool_balances')->where('space_id', self::SPACE)->get() as $bal) {
            self::assertGreaterThanOrEqual(0, (int) $bal->granted);
            self::assertGreaterThanOrEqual(0, (int) $bal->held);
            self::assertGreaterThanOrEqual(0, (int) $bal->used);
            self::assertGreaterThanOrEqual(0, (int) $bal->frozen);
            self::assertGreaterThanOrEqual(0, (int) $bal->expired);
        }
        foreach ($this->db->table('trf_grants')->where('space_id', self::SPACE)->get() as $grant) {
            self::assertGreaterThanOrEqual(0, (int) $grant->granted);
            self::assertGreaterThanOrEqual(0, (int) $grant->held);
            self::assertGreaterThanOrEqual(0, (int) $grant->used);
            self::assertGreaterThanOrEqual(0, (int) $grant->frozen);
            self::assertGreaterThanOrEqual(0, (int) $grant->expired);
        }
        self::assertSame([], $this->app->make(VerifyProjections::class)->verify(self::SPACE));
    }

    /**
     * @param  resource  $readyPipe
     * @param  resource  $goPipe
     * @return array{backend_pid: int, deadlocks: int, reserve_succeeded: int, commit_succeeded: int, freeze_succeeded: int, errors: list<string>}
     */
    private function runChaosWorker(
        int $workerIdx,
        string $meter,
        string $poolA,
        string $poolB,
        string $gA1,
        string $gB1,
        mixed $readyPipe,
        mixed $goPipe,
    ): array {
        DB::purge('pgsql');
        DB::purge('pgsql::direct');
        $db = CentralConnection::database();
        $backendPid = (int) $db->scalar('SELECT pg_backend_pid()');

        $reserve = $this->app->make(ReserveUsage::class);
        $dispatch = $this->app->make(DispatchReservation::class);
        $settle = $this->app->make(SettleUsage::class);
        $ledger = $this->app->make(GrantLedger::class);

        $subjectName = $workerIdx % 2 === 0 ? 'sub-ab' : 'sub-ba';
        $subject = new Ref('acme', 'workspace', $subjectName);
        $query = new AccessQuery(new Ref('tariffler', 'space', self::SPACE), $subject, $subject, 'tokens');

        fwrite($readyPipe, "ready\n");
        fclose($readyPipe);
        stream_get_contents($goPipe);

        $deadlocks = 0;
        $reserveSucceeded = 0;
        $commitSucceeded = 0;
        $freezeSucceeded = 0;
        $errors = [];

        for ($iter = 0; $iter < 4; $iter++) {
            try {
                if ($workerIdx % 4 === 3) {
                    $pool = ($iter % 2 === 0) ? $poolA : $poolB;
                    $grant = ($iter % 2 === 0) ? $gA1 : $gB1;
                    $ev = new Ref('commerce', 'ev', "w{$workerIdx}-i{$iter}");
                    $frzIn = GrantLedger::refundFreezeInput($pool, '5', 'chaos-freeze', $ev);
                    $frz = $ledger->prepareRefundFreeze(
                        $this->proof(GrantLedger::PREPARE_REFUND_FREEZE, $grant, "frz-{$workerIdx}-{$iter}", $frzIn),
                        $pool, '5', 'chaos-freeze', $ev,
                    );
                    if ($frz->resultCode === CommandResultCode::Succeeded && $frz->resultRef !== null) {
                        $freezeSucceeded++;
                        $relIn = GrantLedger::releaseFreezeInput($pool, $frz->resultRef, 'chaos-release', $ev);
                        $rel = $ledger->releaseRefundFreeze(
                            $this->proof(GrantLedger::RELEASE_REFUND_FREEZE, $grant, "rel-{$workerIdx}-{$iter}", $relIn),
                            $pool, $frz->resultRef, 'chaos-release', $ev,
                        );
                        if ($rel->resultCode === CommandResultCode::Succeeded) {
                            $freezeSucceeded++;
                        }
                    }

                    continue;
                }

                $opKey = "chaos-w{$workerIdx}-i{$iter}";
                $identity = $this->commandIdentity($query, "w{$workerIdx}", ReserveUsage::ACTION, $opKey, ReserveUsage::input($query, $meter, '15'));
                $prepared = $reserve->prepareReserve($identity, $query, $meter, '15');

                $db->beginTransaction();
                try {
                    $res = $reserve->executePreparedReserve($db, $prepared);
                    $db->commit();
                } catch (Throwable $e) {
                    if ($db->transactionLevel() > 0) {
                        $db->rollBack();
                    }
                    throw $e;
                }

                if ($res->command->resultCode === CommandResultCode::Succeeded && $res->reservationId !== null) {
                    $reserveSucceeded++;
                    $dispIn = DispatchReservation::input($query, $res->reservationId, 1, 1, 'att-1');
                    $dispId = $this->commandIdentity($query, "w{$workerIdx}", DispatchReservation::AUTHORIZE, "d-{$opKey}", $dispIn);
                    $disp = $dispatch->authorizeDispatch($dispId, $query, $res->reservationId, 1, 1, 'att-1');
                    if ($disp->dispatchAuthorized) {
                        $now = CommandJournal::now($db);
                        $fact = new UsageFact(new Ref('acme', 'source', "w{$workerIdx}"), "f-{$opKey}", 'att-1', $meter, 'token', '15', $this->start, $now, new Ref('commerce', 'ev', $opKey), workRef: $opKey);
                        $cIn = SettleUsage::settleInput($query, $res->reservationId, $fact);
                        $cId = $this->commandIdentity($query, "w{$workerIdx}", SettleUsage::SETTLE, "s-{$opKey}", $cIn);
                        $pCommit = $settle->prepareCommit($cId, $query, $res->reservationId, $fact);
                        $db->beginTransaction();
                        try {
                            $settled = $settle->executePreparedCommit($db, $pCommit);
                            $db->commit();
                            if ($settled->command->resultCode === CommandResultCode::Succeeded) {
                                $commitSucceeded++;
                            }
                        } catch (Throwable $e) {
                            if ($db->transactionLevel() > 0) {
                                $db->rollBack();
                            }
                            throw $e;
                        }
                    }
                }
            } catch (Throwable $e) {
                if (CommandJournal::hasSqlState($e, '40P01')) {
                    $deadlocks++;
                }
                $errors[] = "w{$workerIdx}:i{$iter} -> ".$e->getMessage();
            }
        }

        return [
            'backend_pid' => $backendPid,
            'deadlocks' => $deadlocks,
            'reserve_succeeded' => $reserveSucceeded,
            'commit_succeeded' => $commitSucceeded,
            'freeze_succeeded' => $freezeSucceeded,
            'errors' => $errors,
        ];
    }

    private function commandIdentity(AccessQuery $query, string $sourceId, string $action, string $key, array $input): CommandIdentity
    {
        $identity = CommandIdentity::fromPayload($query->space, new Ref('acme', 'source', $sourceId), $action, $key, $input);
        $this->operationDigests[$action.':'.$key] = $identity->inputDigest;

        return $identity;
    }

    public function digestFor(string $action, string $operationKey): ?string
    {
        return $this->operationDigests[$action.':'.$operationKey] ?? null;
    }

    private function bindChaosAuthority(): void
    {
        $test = $this;
        $this->app->instance(AuthorityVerifier::class, new class($test) implements AuthorityVerifier
        {
            public function __construct(private readonly D6DeadlockChaosPostgresTest $test) {}

            public function verify(AccessQuery $query, string $action, ?string $operationKey = null): AuthorityProof
            {
                $now = CommandJournal::now(CentralConnection::database(direct: true));
                $digest = $operationKey === null ? null : $this->test->digestFor($action, $operationKey);

                return new AuthorityProof($action, $query->actor, $query->beneficiary, $query->serviceContext, $operationKey, [
                    new AuthorityEvidence(
                        new Ref('commerce', 'authority', 'id'),
                        new Ref('commerce', 'stream', 'main'),
                        $query->actor,
                        1,
                        1,
                        $now,
                        $now->modify('+10 minutes'),
                        $action,
                        EvidenceOutcome::Allow,
                        $digest,
                    ),
                ]);
            }
        });
    }

    private function proof(string $action, string $resource, string $key, array $input, int $revision = 0): AdminProof
    {
        $actor = new Ref('commerce', 'actor', 'admin');
        $source = new Ref('commerce', 'source', 'admin');
        $digest = AdminProof::digest($actor, $source, self::SPACE, $action, $resource, $key, $revision, $input);

        return new AdminProof($actor, $source, self::SPACE, $action, $resource, $key, $digest, $this->start->modify('+5 days'));
    }
}
