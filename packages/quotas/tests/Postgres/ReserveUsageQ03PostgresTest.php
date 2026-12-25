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
use Tariffler\Quotas\Enums\PoolMode;
use Tariffler\Quotas\Enums\ReservationState;
use Tariffler\Quotas\Funding\ConfigureFunding;
use Tariffler\Quotas\Funding\FundingCalendar;
use Tariffler\Quotas\Funding\GrantLedger;
use Tariffler\Quotas\QuotasServiceProvider;
use Tariffler\Quotas\Storage\VerifyProjections;
use Tariffler\Quotas\Tests\Concurrency\ReservationHarness as Fixture;
use Tariffler\Quotas\Usage\ReadUsage;
use Tariffler\Quotas\Usage\ReservePlanner;
use Tariffler\Quotas\Usage\ReserveUsage;
use Tariffler\Testkit\Barrier;

require_once __DIR__.'/../Concurrency/ReservationHarness.php';

final class ReserveUsageQ03PostgresTest extends TestCase
{
    private PostgresConnection $db;

    private PostgresConnection $direct;

    private Fixture $fixture;

    private string $schema;

    private string $meter;

    private string $poolA;

    private string $poolB;

    private string $bindingBId;

    private string $consentId;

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
        $this->schema = 'q03_'.bin2hex(random_bytes(6));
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

    /**
     * Z2 + E3.2/reserve-split + E5.4/original (pre-dispatch) + abort before commit + lost response after commit
     * + movement matching + replay + different volume conflict + rollback verification.
     */
    public function test_z2_abort_between_parts_then_lost_response_after_commit_replay_conflict_and_rollback_check(): void
    {
        $this->seedFunding('300', '1000');
        $reserve = $this->app->make(ReserveUsage::class);
        $reader = $this->app->make(ReadUsage::class);
        $verify = $this->app->make(VerifyProjections::class);

        // Step 1: Reserve A = 800 from pool 1000
        $queryA = Fixture::query('A');
        $identityA = $this->fixture->identity($queryA, ReserveUsage::ACTION, 'reserve-a', ReserveUsage::input($queryA, $this->meter, '800'));
        $receiptA = $reserve->reserve($identityA, $queryA, $this->meter, '800');
        self::assertSame(CommandResultCode::Succeeded, $receiptA->command->resultCode);
        self::assertSame('800', $receiptA->includedMax);
        self::assertSame('0', $receiptA->billableMax);
        self::assertSame('200', $reader->remaining(Fixture::query('B'), $this->meter)['available']);

        // Step 2: Abort transaction BETWEEN parts of B (before commit) using a PG trigger on ordinal = 2
        $partsTable = $this->db->getQueryGrammar()->wrapTable('trf_reservation_parts');
        $this->db->statement("CREATE FUNCTION fail_second_part() RETURNS trigger LANGUAGE plpgsql AS \$\$ BEGIN IF NEW.ordinal = 2 THEN RAISE EXCEPTION 'abort between parts of B' USING ERRCODE = 'P0001'; END IF; RETURN NEW; END \$\$");
        $this->db->statement("CREATE TRIGGER q03_abort_part2 BEFORE INSERT ON $partsTable FOR EACH ROW EXECUTE FUNCTION fail_second_part()");

        $queryB = Fixture::query('B');
        $identityB = $this->fixture->identity($queryB, ReserveUsage::ACTION, 'reserve-b', ReserveUsage::input($queryB, $this->meter, '500'));
        try {
            $reserve->reserve($identityB, $queryB, $this->meter, '500');
            self::fail('Expected transaction abort between part 1 and part 2 of B.');
        } catch (QueryException $error) {
            self::assertSame('P0001', $error->errorInfo[0]);
            self::assertStringContainsString('abort between parts of B', $error->getMessage());
        } finally {
            $this->db->statement("DROP TRIGGER q03_abort_part2 ON $partsTable");
            $this->db->statement('DROP FUNCTION fail_second_part()');
        }

        // Verify ZERO partial B rows, ZERO journal entry for B, 200 still free, 0 consent held
        self::assertNull($reader->status($identityB));
        self::assertSame(1, $this->db->table('trf_reservations')->count());
        self::assertSame(1, $this->db->table('trf_reservation_parts')->count());
        self::assertSame(1, $this->db->table('trf_window_work')->count());
        self::assertSame('200', $reader->remaining($queryB, $this->meter)['available']);
        self::assertSame('800', $this->db->table('trf_pool_balances')->where('pool_id', $this->poolA)->value('held'));
        self::assertSame('0', $this->db->table('trf_consent_windows')->value('held') ?? '0');
        self::assertSame([], $verify->verify(Fixture::SPACE));

        // Step 3: Lost response AFTER commit for B = 500 (separate worker crashes after commit before replying)
        [$workerB] = $this->worker('B', 'reserve-b', ReserveUsage::ACTION, $this->meter, '500', 'crash');
        (new Barrier($workerB))->awaitLine('/^committed$/');
        $workerB->stop(0);

        // Recover B by key via ReadUsage::status
        $statusB = $reader->status($identityB);
        self::assertNotNull($statusB);
        self::assertSame(CommandResultCode::Succeeded, $statusB->command->resultCode);
        self::assertSame(ReservationState::Held, $statusB->currentState);
        self::assertSame(1, $statusB->currentStateVersion);
        self::assertSame(1, $statusB->currentFence);
        self::assertNull($statusB->currentAttempt);
        self::assertFalse($statusB->dispatchAuthorized);
        self::assertSame('200', $statusB->includedMax);
        self::assertSame('300', $statusB->billableMax);

        // Verify E5.4 pre-dispatch parts & qualification in snapshot before any dispatch
        $partsB = $this->db->table('trf_reservation_parts')
            ->where('reservation_id', $statusB->reservationId)
            ->orderBy('ordinal')
            ->get()
            ->all();
        self::assertCount(2, $partsB);
        self::assertSame('200', $partsB[0]->included_max);
        self::assertSame('0', $partsB[0]->billable_max);
        self::assertSame('0', $partsB[1]->included_max);
        self::assertSame('300', $partsB[1]->billable_max);

        $snapshotRow = $this->db->table('trf_decision_snapshots')->where('id', $statusB->snapshotId)->sole();
        $snapshotBody = CanonicalJson::decodeStoredObject($snapshotRow->body);
        self::assertSame('200', $snapshotBody->included_max);
        self::assertSame('300', $snapshotBody->billable_max);
        self::assertSame('M1', $snapshotBody->commercial_mapping->billingAccountRef->external_id);
        self::assertSame('token-v1', $snapshotBody->commercial_mapping->priceRef->external_id);
        self::assertSame('period', $snapshotBody->commercial_mapping->periodRef);
        self::assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $snapshotBody->balance_version);

        // Match pure ReservePlanner movements against persisted trf_movements for B
        $grantRow = $this->db->table('trf_grants')->where('pool_id', $this->poolA)->sole();
        $bindingWinRow = $this->db->table('trf_binding_windows')->where('id', $partsB[0]->binding_window_id)->sole();
        $consentWinRow = $this->db->table('trf_consent_windows')->where('id', $partsB[1]->consent_window_id)->sole();
        $purePlan = ReservePlanner::plan(
            $this->meter,
            'token',
            '500',
            new DateTimeImmutable($snapshotRow->effective_at),
            (int) $snapshotRow->known_seq,
            null,
            $this->bindingBId,
            1,
            $this->poolA,
            [1 => $this->poolA],
            $bindingWinRow->id,
            [$bindingWinRow->id],
            [],
            [$this->poolA => ['pool_id' => $this->poolA, 'mode' => PoolMode::FiniteGrants->value, 'granted' => '1000', 'held' => '800', 'used' => '0']],
            [$this->poolA => [['id' => $grantRow->id, 'pool_id' => $this->poolA, 'granted' => '1000', 'held' => '800', 'used' => '0', 'expired' => '0', 'expires_at' => $grantRow->expires_at]]],
            [$bindingWinRow->id => ['limit' => '1000', 'available' => '1000', 'binding_ids' => [$this->bindingBId]]],
            Fixture::ref('basis', 'M1')->key(),
            Fixture::ref('basis', 'M1')->key(),
            [
                'id' => $this->consentId,
                'revision' => 1,
                'mode' => 'postpaid',
                'unit' => 'token',
                'billing_route_version' => 'v1',
                'cap_id' => $consentWinRow->id,
                'cap_available' => '300',
                'cap_limit' => '300',
            ],
            ['consent_id' => $this->consentId, 'version' => 'v1', 'valid_until' => (new DateTimeImmutable($snapshotRow->effective_at))->modify('+10 minutes')],
        );
        self::assertTrue($purePlan['ok']);
        self::assertSame($snapshotBody->balance_version, $purePlan['balance_version']);
        $persistedMovementsB = $this->db->table('trf_movements')
            ->whereIn('reservation_part_id', array_column($partsB, 'id'))
            ->get()
            ->all();
        $match = ReservePlanner::matchMovements($purePlan['movements'], $persistedMovementsB);
        self::assertTrue($match['matched'], json_encode($match, JSON_THROW_ON_ERROR));

        // Step 4: Replay B with SAME key and SAME volume (500) -> no new hold, accepted B is NOT released
        $movementsBeforeReplay = $this->db->table('trf_movements')->count();
        $replayB = $reserve->reserve($identityB, $queryB, $this->meter, '500');
        self::assertTrue($replayB->command->replayed);
        self::assertSame(CommandResultCode::Succeeded, $replayB->command->resultCode);
        self::assertSame($statusB->reservationId, $replayB->reservationId);
        self::assertSame('200', $replayB->includedMax);
        self::assertSame('300', $replayB->billableMax);
        self::assertSame($movementsBeforeReplay, $this->db->table('trf_movements')->count());
        self::assertSame(2, $this->db->table('trf_reservations')->count());

        // Step 5: Repeat B key with DIFFERENT volume (450) -> IdempotencyConflict, accepted B intact
        $conflictIdentity = $this->fixture->identity($queryB, ReserveUsage::ACTION, 'reserve-b', ReserveUsage::input($queryB, $this->meter, '450'));
        $conflictB = $reserve->reserve($conflictIdentity, $queryB, $this->meter, '450');
        self::assertSame(CommandResultCode::IdempotencyConflict, $conflictB->command->resultCode);
        self::assertSame($movementsBeforeReplay, $this->db->table('trf_movements')->count());
        self::assertSame(2, $this->db->table('trf_reservations')->count());

        // Step 6: Rollback check (pause reserves, find accepted B by key, check balance & version, B not released)
        $afterCheck = $reader->status($identityB);
        self::assertNotNull($afterCheck);
        self::assertSame(ReservationState::Held, $afterCheck->currentState);
        self::assertSame(1, $afterCheck->currentStateVersion);
        self::assertSame(1, $afterCheck->currentFence);
        self::assertSame('0', $reader->remaining($queryB, $this->meter)['available']);
        self::assertSame('1000', $this->db->table('trf_pool_balances')->where('pool_id', $this->poolA)->value('held'));
        self::assertSame('300', $this->db->table('trf_consent_windows')->sole()->held);
        self::assertSame([], $verify->verify(Fixture::SPACE));
    }

    public function test_expected_balance_version_conflict_rejects_atomically_and_fresh_version_succeeds(): void
    {
        $grantExpiresAt = $this->start->modify('+30 days');
        $this->seedFunding('300', '1000', grantExpiresAt: $grantExpiresAt);
        $reserve = $this->app->make(ReserveUsage::class);
        $reader = $this->app->make(ReadUsage::class);
        $verify = $this->app->make(VerifyProjections::class);

        // Verify grant has a non-null expires_at in PG19 and consent held is 0 before A/B
        $grantRow = $this->db->table('trf_grants')->where('pool_id', $this->poolA)->sole();
        self::assertNotNull($grantRow->expires_at);
        self::assertSame('0', $this->db->table('trf_consent_windows')->value('held') ?? '0');

        // Real pre-reserve balance version computed from committed DB state BEFORE A=800 (no DB window UUIDs)
        $versionBeforeA = $this->computePreReserveBalanceVersionForB();

        $queryA = Fixture::query('A');
        $identityA = $this->fixture->identity($queryA, ReserveUsage::ACTION, 'reserve-a', ReserveUsage::input($queryA, $this->meter, '800'));
        $receiptA = $reserve->reserve($identityA, $queryA, $this->meter, '800');
        self::assertSame(CommandResultCode::Succeeded, $receiptA->command->resultCode);

        // Real pre-reserve balance version computed from committed DB state AFTER A=800 (no DB window UUIDs)
        $versionAfterA = $this->computePreReserveBalanceVersionForB();
        $versionAfterAIso = $this->computePreReserveBalanceVersionForB(CatalogStore::timestamp($grantExpiresAt));
        self::assertNotSame($versionBeforeA, $versionAfterA);
        self::assertSame($versionAfterA, $versionAfterAIso);

        // Stale real version (from before A=800) must reject atomically with zero B rows
        $queryB = Fixture::query('B');
        $staleIdentityB = $this->fixture->identity($queryB, ReserveUsage::ACTION, 'reserve-b-stale', ReserveUsage::input($queryB, $this->meter, '500'));
        $rejected = $reserve->reserve($staleIdentityB, $queryB, $this->meter, '500', expectedBalanceVersion: $versionBeforeA);

        self::assertSame(CommandResultCode::Rejected, $rejected->command->resultCode);
        self::assertSame('balance_version_conflict', $rejected->reason);
        self::assertNull($rejected->reservationId);
        self::assertSame(1, $this->db->table('trf_reservations')->count());
        self::assertSame(1, $this->db->table('trf_reservation_parts')->count());
        self::assertSame('200', $reader->remaining($queryB, $this->meter)['available']);
        self::assertSame('0', $this->db->table('trf_consent_windows')->value('held') ?? '0');
        self::assertSame([], $verify->verify(Fixture::SPACE));

        // Now reserve B with the exact current balance version computed BEFORE calling reserve B
        $freshIdentityB = $this->fixture->identity($queryB, ReserveUsage::ACTION, 'reserve-b-fresh', ReserveUsage::input($queryB, $this->meter, '500'));
        $freshReceipt = $reserve->reserve($freshIdentityB, $queryB, $this->meter, '500', expectedBalanceVersion: $versionAfterA);
        self::assertSame(CommandResultCode::Succeeded, $freshReceipt->command->resultCode);
        self::assertSame('200', $freshReceipt->includedMax);
        self::assertSame('300', $freshReceipt->billableMax);
        $snapshotRow = $this->db->table('trf_decision_snapshots')->where('id', $freshReceipt->snapshotId)->sole();
        $snapshotBody = CanonicalJson::decodeStoredObject($snapshotRow->body);
        self::assertSame($versionAfterA, $snapshotBody->balance_version);
        self::assertSame([], $verify->verify(Fixture::SPACE));
    }

    public function test_unqualified_billing_route_leaves_200_included_available_and_zero_parts(): void
    {
        $this->seedFunding('300', '1000');
        $reserve = $this->app->make(ReserveUsage::class);
        $reader = $this->app->make(ReadUsage::class);
        $verify = $this->app->make(VerifyProjections::class);

        $queryA = Fixture::query('A');
        $identityA = $this->fixture->identity($queryA, ReserveUsage::ACTION, 'reserve-a', ReserveUsage::input($queryA, $this->meter, '800'));
        self::assertSame(CommandResultCode::Succeeded, $reserve->reserve($identityA, $queryA, $this->meter, '800')->command->resultCode);

        // Simulate missing/unqualified paid route (E5.4/unqualified)
        $this->fixture->routeVersion = 'unqualified-version';
        $queryB = Fixture::query('B');
        $identityB = $this->fixture->identity($queryB, ReserveUsage::ACTION, 'reserve-b-unqual', ReserveUsage::input($queryB, $this->meter, '500'));
        $rejected = $reserve->reserve($identityB, $queryB, $this->meter, '500');

        self::assertSame(CommandResultCode::Rejected, $rejected->command->resultCode);
        self::assertSame('billing_route_unqualified', $rejected->reason);
        self::assertNull($rejected->reservationId);
        self::assertFalse($rejected->dispatchAuthorized);
        self::assertSame(1, $this->db->table('trf_reservations')->count());
        self::assertSame(1, $this->db->table('trf_reservation_parts')->count());
        self::assertSame('200', $reader->remaining($queryB, $this->meter)['available']);
        self::assertSame('0', $this->db->table('trf_consent_windows')->value('held') ?? '0');
        self::assertSame([], $verify->verify(Fixture::SPACE));
    }

    public function test_e32_shared_cap_race_has_one_winner_and_200_held(): void
    {
        $this->seedFunding('300', '0', separatePools: true);
        [$a, $aInput] = $this->worker('A', 'shared-cap-a', ReserveUsage::ACTION, $this->meter, '200', 'pause');
        (new Barrier($a))->awaitLine('/^holding$/');
        [$b, , $bPid] = $this->worker('B', 'shared-cap-b', ReserveUsage::ACTION, $this->meter, '200');
        $this->awaitLock($b, $bPid, 'trf_consent_windows');
        self::assertNotSame($this->poolA, $this->poolB);
        $aInput->write("commit\n");
        $aInput->close();

        $resA = $this->workerResult($a);
        $resB = $this->workerResult($b);
        self::assertSame('succeeded', $resA['code']);
        self::assertSame('200', $resA['body']['billable_max']);
        self::assertSame('rejected', $resB['code']);
        self::assertSame('consent_cap_exceeded', $resB['body']['reason']);
        self::assertSame('200', $this->db->table('trf_consent_windows')->sole()->held);
        self::assertSame(1, $this->db->table('trf_reservations')->count());
        self::assertSame([], $this->app->make(VerifyProjections::class)->verify(Fixture::SPACE));
    }

    private function seedFunding(string $cap, string $initial, bool $separatePools = false, ?DateTimeImmutable $grantExpiresAt = null): void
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
        $this->poolA = $this->pool('A', $initial, $grantExpiresAt);
        $this->poolB = $separatePools ? $this->pool('B', $initial, $grantExpiresAt) : $this->poolA;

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
            if ($school === 'B') {
                $this->bindingBId = (string) $bound->resultRef;
            }
            $this->seedHead('subject', $subject->key());
        }
        $this->seedHead('stream', AuthorityHeads::STREAM_SCOPE_KEY);
        $consent = ['bucket', $basis, $payer, $payer, Fixture::ref('agreement', 'M1'), '1', Fixture::ref('component', 'overage'),
            $this->meter, 'token', $cap, $this->calendar, 'postpaid', $evidence, str_repeat('b', 64), $this->start, null,
            Fixture::ref('price', 'token-v1'), 'v1'];
        $result = $funding->setConsent($this->proof(ConfigureFunding::SET_CONSENT, 'M1', 'consent', ConfigureFunding::consentInput(...$consent)), 0, ...$consent);
        self::assertSame(CommandResultCode::Succeeded, $result->resultCode);
        $this->consentId = (string) $result->resultRef;

        $this->db->table('trf_stream_windows')->insert([
            'space_id' => Fixture::SPACE, 'id' => (string) Str::uuid(), 'export_partition' => 'M1', 'period_ref' => 'period',
            'starts_at' => CatalogStore::timestamp($this->start), 'ends_at' => CatalogStore::timestamp($this->start->modify('+3 days')),
            'basis_refs' => CanonicalJson::encode([$basis]),
        ]);
    }

    private function pool(string $label, string $initial, ?DateTimeImmutable $grantExpiresAt = null): string
    {
        $owner = Fixture::ref('owner', $label);
        $args = [$owner, $this->meter, PoolMode::FiniteGrants, $this->calendar];
        $key = 'pool-'.$label;
        $receipt = $this->app->make(ConfigureFunding::class)->registerPool(
            $this->proof(ConfigureFunding::REGISTER_POOL, $key, $key, ConfigureFunding::poolInput(...$args)), ...$args,
        );
        self::assertSame(CommandResultCode::Succeeded, $receipt->resultCode);
        $pool = (string) $receipt->resultRef;
        if ($initial !== '0') {
            $args = ['initial', $owner, '1', $initial, $this->start, $grantExpiresAt, Fixture::ref('evidence', 'grant')];
            $grant = $this->app->make(GrantLedger::class)->issueGrant(
                $this->proof(GrantLedger::ISSUE_GRANT, $pool, 'grant-'.$label, GrantLedger::issueInput(...$args)), ...$args,
            );
            self::assertSame(CommandResultCode::Succeeded, $grant->resultCode);
        }

        return $pool;
    }

    /**
     * Compute ReservePlanner::balanceVersion() strictly from committed PG19 state BEFORE calling reserve B,
     * without knowing any lazily-materialized trf_binding_windows.id or trf_consent_windows.id.
     */
    private function computePreReserveBalanceVersionForB(?string $expiresAtOverride = null): string
    {
        $policyEpoch = (int) $this->db->table('trf_spaces')->where('id', Fixture::SPACE)->value('policy_epoch');
        $binding = $this->db->table('trf_pool_bindings')->where('id', $this->bindingBId)->sole();
        $poolRow = $this->db->table('trf_pools')->where('id', $binding->pool_id)->sole();
        $balanceRow = $this->db->table('trf_pool_balances')->where('pool_id', $binding->pool_id)->sole();
        $grants = [];
        foreach ($this->db->table('trf_grants')->where('pool_id', $binding->pool_id)->get() as $grant) {
            $grants[] = [
                'id' => $grant->id,
                'pool_id' => $grant->pool_id,
                'granted' => (string) $grant->granted,
                'held' => (string) $grant->held,
                'used' => (string) $grant->used,
                'expired' => (string) $grant->expired,
                'frozen' => (string) ($grant->frozen ?? '0'),
                'expires_at' => $expiresAtOverride ?? ($grant->expires_at !== null ? (string) $grant->expires_at : null),
                'voided_at' => $grant->voided_at !== null ? (string) $grant->voided_at : null,
            ];
        }

        $periodKey = $this->calendar->period(CommandJournal::now($this->db))['key'];
        $bindingWindows = [];
        if ($binding->sublimit_key !== null && $binding->sublimit_minor !== null) {
            $winRow = $this->db->table('trf_binding_windows')
                ->where('pool_id', $binding->pool_id)
                ->where('sublimit_key', $binding->sublimit_key)
                ->where('period_key', $periodKey)
                ->first();
            $committed = $winRow === null ? '0' : bcadd((string) $winRow->held, (string) $winRow->used, 0);
            $available = bccomp((string) $binding->sublimit_minor, $committed, 0) > 0
                ? bcsub((string) $binding->sublimit_minor, $committed, 0)
                : '0';
            $bindingWindows[] = [
                'limit' => (string) $binding->sublimit_minor,
                'available' => $available,
                'binding_ids' => [$binding->id],
            ];
        }

        $consentRow = $this->db->table('trf_consents')->where('id', $this->consentId)->sole();
        $consentWinRow = $this->db->table('trf_consent_windows')->first();
        $capCommitted = $consentWinRow === null ? '0' : bcadd((string) $consentWinRow->held, (string) $consentWinRow->used, 0);
        $capAvailable = bccomp((string) $consentRow->cap_minor, $capCommitted, 0) > 0
            ? bcsub((string) $consentRow->cap_minor, $capCommitted, 0)
            : '0';

        return ReservePlanner::balanceVersion(
            $policyEpoch,
            $binding->id,
            (int) $binding->revision,
            [$binding->pool_id => [
                'pool_id' => $binding->pool_id,
                'mode' => (string) $poolRow->mode,
                'granted' => $balanceRow->granted !== null ? (string) $balanceRow->granted : null,
                'held' => (string) $balanceRow->held,
                'used' => (string) $balanceRow->used,
                'expired' => (string) ($balanceRow->expired ?? '0'),
                'frozen' => (string) ($balanceRow->frozen ?? '0'),
            ]],
            [$binding->pool_id => $grants],
            $bindingWindows,
            [
                'id' => $consentRow->id,
                'revision' => (int) $consentRow->revision,
                'mode' => (string) $consentRow->mode,
                'unit' => (string) $consentRow->unit,
                'billing_route_version' => $consentRow->billing_route_version !== null ? (string) $consentRow->billing_route_version : null,
                'cap_id' => null,
                'cap_limit' => (string) $consentRow->cap_minor,
                'cap_available' => $capAvailable,
            ],
        );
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

    /** @return array{Process, InputStream, int} */
    private function worker(string $school, string $key, string $action, string $target, string $value, string $pause = ''): array
    {
        $pipe = new InputStream;
        $worker = new Process([
            PHP_BINARY, dirname(__DIR__).'/Concurrency/reservation-worker.php', $this->schema, $school, $key, $action, $target, $value, $pause,
        ], input: $pipe, timeout: 15);
        $this->workers[] = $worker;
        $worker->start();
        $pid = (int) (new Barrier($worker))->awaitLine('/^\d+$/');
        self::assertGreaterThan(0, $pid);
        self::assertNotSame($this->db->scalar('SELECT pg_backend_pid()'), $pid);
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
