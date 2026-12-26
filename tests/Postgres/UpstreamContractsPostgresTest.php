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
use Packman\Plugins\Contracts\Contributions\Extensions;
use Packman\Plugins\Laravel\PluginsServiceProvider;
use PHPUnit\Framework\Attributes\TestWith;
use Tariffler\Core\Access\AuthorityHeads;
use Tariffler\Core\Access\DecideAccess;
use Tariffler\Core\Access\PolicyView;
use Tariffler\Core\Access\SignedSnapshotExporter;
use Tariffler\Core\Catalog\AssignPlan;
use Tariffler\Core\Catalog\BuiltinFeatureEvaluator;
use Tariffler\Core\Catalog\PublishPlanVersion;
use Tariffler\Core\Contracts\AuthorityVerifier;
use Tariffler\Core\Contracts\CoverageContributor;
use Tariffler\Core\Contracts\FeatureEvaluator;
use Tariffler\Core\Data\AccessBatchQuery;
use Tariffler\Core\Data\AccessQuery;
use Tariffler\Core\Data\AdminProof;
use Tariffler\Core\Data\AuthorityEvidence;
use Tariffler\Core\Data\AuthorityProof;
use Tariffler\Core\Data\CanonicalJson;
use Tariffler\Core\Data\CommandIdentity;
use Tariffler\Core\Data\CoverageCandidate;
use Tariffler\Core\Data\FeatureEvaluation;
use Tariffler\Core\Data\PlanTermView;
use Tariffler\Core\Data\Ref;
use Tariffler\Core\Data\SubjectRef;
use Tariffler\Core\Database\CentralConnection;
use Tariffler\Core\Enums\CommandResultCode;
use Tariffler\Core\Enums\DecisionReason;
use Tariffler\Core\Enums\EvidenceOutcome;
use Tariffler\Core\Enums\FundingMode;
use Tariffler\Core\Enums\OverridePolicy;
use Tariffler\Core\Enums\RuleState;
use Tariffler\Core\Storage\CatalogStore;
use Tariffler\Core\Storage\CommandJournal;
use Tariffler\Core\TarifflerServiceProvider;
use Tariffler\Quotas\Data\UsageFact;
use Tariffler\Quotas\Enums\PoolMode;
use Tariffler\Quotas\Enums\ReservationState;
use Tariffler\Quotas\Funding\ConfigureFunding;
use Tariffler\Quotas\Funding\FundingCalendar;
use Tariffler\Quotas\Funding\GrantLedger;
use Tariffler\Quotas\QuotasServiceProvider;
use Tariffler\Quotas\Storage\VerifyProjections;
use Tariffler\Quotas\Usage\CorrectUsage;
use Tariffler\Quotas\Usage\DispatchReservation;
use Tariffler\Quotas\Usage\ReadUsage;
use Tariffler\Quotas\Usage\ReserveUsage;
use Tariffler\Quotas\Usage\SettleUsage;

final class UpstreamContractsPostgresTest extends TestCase
{
    private const string SPACE = 'a1000000-0000-4000-8000-000000000001';

    private const string PREFIX = 'p01_';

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
        $this->schema = 'p01_contracts_'.bin2hex(random_bytes(6));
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
        Config::set('tariffler.authority.require_proof_for_read', false);
        Config::set('database.connections.tariffler_unused_default', [
            'driver' => 'pgsql',
            'host' => '127.0.0.1',
            'port' => '1',
            'database' => 'tariffler_unused_default',
            'username' => 'tariffler_unused',
            'password' => '',
        ]);
        Config::set('database.default', 'tariffler_unused_default');
        $this->db = CentralConnection::database();
        $this->app->make('migrator')->path(dirname(__DIR__, 2).'/packages/core/database/migrations');
        $this->app->make('migrator')->path(dirname(__DIR__, 2).'/packages/quotas/database/migrations');
        self::assertSame(0, Artisan::call('migrate', ['--database' => 'pgsql::direct', '--force' => true]), Artisan::output());
        $this->start = CommandJournal::now($this->db)->modify('-1 day');
        $this->calendar = new FundingCalendar(new Ref('commerce', 'calendar', 'utc'), 'v1', 'UTC');
        $this->db->table('trf_spaces')->insert([
            'id' => self::SPACE, 'seller_namespace' => 'commerce', 'seller_type' => 'seller',
            'seller_external_id' => 'seller-1', 'environment' => 'test', 'namespace' => 'acme', 'space_key' => 'contracts',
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
                $this->db->statement("DROP SCHEMA $this->schema CASCADE");
                DB::purge('pgsql');
            }
        } finally {
            parent::tearDown();
        }
    }

    public function test_pr1_pr2_pr8_batch_compilation_attributes_and_signed_snapshot_export(): void
    {
        $customEvaluator = new class implements FeatureEvaluator
        {
            public function id(): string
            {
                return 'custom.attributed';
            }

            public function version(): string
            {
                return '1';
            }

            public function validate(array $params, string $schemaVersion): void {}

            public function evaluate(PlanTermView $term, array $overrides, array $context): FeatureEvaluation
            {
                return new FeatureEvaluation($term->ruleState, $term->limitMinor, ['seat_cap' => 25, 'region' => 'eu']);
            }
        };
        $extensions = $this->createStub(Extensions::class);
        $builtin = new BuiltinFeatureEvaluator;
        $extensions->method('handler')->willReturnCallback(
            static fn (string $slot, string $key): object => $key === 'custom.attributed@1' ? $customEvaluator : $builtin,
        );
        $this->app->instance(Extensions::class, $extensions);

        $planId = (string) Str::uuid();
        $f1 = (string) Str::uuid();
        $f2 = (string) Str::uuid();
        $this->db->table('trf_plans')->insert(['space_id' => self::SPACE, 'id' => $planId, 'plan_key' => 'pro', 'family_key' => 'core', 'title' => 'Pro']);
        $this->db->table('trf_features')->insert([
            [
                'space_id' => self::SPACE, 'id' => $f1, 'feature_key' => 'seats.limit', 'definition_version' => 1,
                'kind' => 'metered', 'requires_context' => false, 'handler_id' => 'custom.attributed', 'handler_version' => '1',
                'config_schema_ref' => (new Ref('commerce', 'schema', 'v1'))->key(), 'config_schema_version' => '1',
            ],
            [
                'space_id' => self::SPACE, 'id' => $f2, 'feature_key' => 'api.access', 'definition_version' => 1,
                'kind' => 'metered', 'requires_context' => false, 'handler_id' => BuiltinFeatureEvaluator::ID, 'handler_version' => '1',
                'config_schema_ref' => (new Ref('commerce', 'schema', 'v1'))->key(), 'config_schema_version' => '1',
            ],
        ]);
        $meterPolicy = new Ref('acme', 'meter-policy', 'seats-v1');
        $draft = $this->app->make(CatalogStore::class)->createDraft(self::SPACE, $planId, 1, terms: [
            'seats.limit' => ['featureId' => $f1, 'ruleState' => RuleState::Limited, 'limitMinor' => '25', 'overridePolicy' => OverridePolicy::Forbidden, 'meterPolicyRef' => $meterPolicy],
            'api.access' => ['featureId' => $f2, 'ruleState' => RuleState::Unlimited, 'overridePolicy' => OverridePolicy::Forbidden],
        ]);
        $publisher = $this->app->make(PublishPlanVersion::class);
        $pub = $publisher->publish(self::SPACE, $draft, 3, 'pub-1', $this->proof(PublishPlanVersion::ACTION, $draft, 'pub-1', $publisher->input(self::SPACE, $draft), 3));
        self::assertNull($pub->rejection);

        $subjectRef = new Ref('acme', 'workspace', 'ws-1');
        $evidence = new Ref('commerce', 'evidence', 'sub');
        $assignInput = AssignPlan::input($draft, $subjectRef, $this->start, null, $evidence);
        $assigned = $this->app->make(AssignPlan::class)->assign(
            self::SPACE, 'sub-1', $draft, $subjectRef, $this->start, null, 0, 'assign-1',
            $this->proof(AssignPlan::ACTION, 'sub-1', 'assign-1', $assignInput), $evidence,
        );
        self::assertNull($assigned->rejection);

        $delegateRef = new Ref('acme', 'workspace', 'ws-delegate');
        $revision = $this->db->table('trf_assignment_revisions')->where('assignment_id', $assigned->resultRef)->sole();
        $candidate = new CoverageCandidate($f2, $assigned->resultRef, $revision->id, $draft, 'delegated', $subjectRef, 0, 1, 0, FundingMode::Delegated);
        $contributor = $this->createStub(CoverageContributor::class);
        $contributor->method('candidates')->willReturnCallback(
            static function (AccessQuery $query, AuthorityProof $proof, PolicyView $policy) use ($delegateRef, $candidate): array {
                if ($query->beneficiary->key() !== $delegateRef->key()) {
                    return [];
                }
                if ($query->featureKey === 'missing.feature') {
                    $policy->reportUnresolvedCoverageChain();

                    return [];
                }

                return [$candidate];
            },
        );
        $extensions->method('resolve')->willReturn([$contributor]);

        $decide = $this->app->make(DecideAccess::class);
        $subject = new SubjectRef(new Ref('tariffler', 'space', self::SPACE), $subjectRef);
        $batch = $decide->decideMany($subject, ['seats.limit', 'api.access', 'missing.feature', '42', '42']);

        self::assertTrue($batch->allows('seats.limit'));
        self::assertTrue($batch->allows('api.access'));
        self::assertFalse($batch->allows('missing.feature'));
        self::assertFalse($batch->allows('42'));
        self::assertSame(['seat_cap' => 25, 'region' => 'eu'], $batch->get('seats.limit')?->attributes);
        self::assertSame($meterPolicy->key(), $batch->get('seats.limit')->meterPolicyRef);
        self::assertNull($batch->get('api.access')?->limitMinor);

        $queries = [];
        $authority = $this->createStub(AuthorityVerifier::class);
        $authority->method('verify')->willReturnCallback(function (AccessQuery $query, string $action) use (&$queries): AuthorityProof {
            self::assertSame(0, $this->db->transactionLevel());
            self::assertSame(0, CentralConnection::database(direct: true)->transactionLevel());
            $queries[] = $query;

            return new AuthorityProof($action, $query->actor, $query->beneficiary, $query->serviceContext, null, []);
        });
        $this->app->instance(AuthorityVerifier::class, $authority);
        $reader = $this->app->make(DecideAccess::class);
        $viewer = new Ref('acme', 'viewer', 'auditor');
        $seller = new Ref('commerce', 'seller', 'seller-1');
        $actor = new Ref('acme', 'actor', 'operator');
        $effective = CommandJournal::now($this->db);
        foreach ([[$effective, null], [null, $batch->get('api.access')->policyEpoch]] as [$knownAt, $epoch]) {
            $queries = [];
            $keys = ['seats.limit', 'api.access'];
            $request = new AccessBatchQuery($subject->space, $actor, $subjectRef, $keys, 'dashboard', $effective,
                $knownAt, $epoch, $viewer, $seller, 'test', 'org.team');
            $historical = $reader->decideMany($request);
            self::assertCount(1, $queries);
            foreach ($keys as $feature) {
                $single = new AccessQuery($subject->space, $actor, $subjectRef, $feature, 'dashboard', $effective,
                    $knownAt, $epoch, $viewer, $seller, 'test', 'org.team');
                if ($feature === $keys[0]) {
                    self::assertEquals($single, $queries[0]);
                }
                self::assertEquals($reader->decide($single), $historical->get($feature));
            }
            self::assertSame(['seat_cap' => 25, 'region' => 'eu'], $historical->get('seats.limit')->evaluatedAttributes);
        }

        $delegate = new SubjectRef($subject->space, $delegateRef);
        foreach ([['missing.feature', 'api.access'], ['api.access', 'missing.feature']] as $keys) {
            $delegated = $decide->decideMany($delegate, $keys);
            self::assertTrue($delegated->allows('api.access'));
            self::assertSame(DecisionReason::UnresolvedChain, $delegated->get('missing.feature')?->reason);
        }

        $kp = sodium_crypto_sign_keypair();
        $exporter = new SignedSnapshotExporter($decide);
        $snapshot = $exporter->exportBatch(
            $subject,
            ['seats.limit', 'api.access', '42'],
            'kid-pg',
            sodium_crypto_sign_secretkey($kp),
            $this->start->modify('+3 days'),
        );
        self::assertTrue(SignedSnapshotExporter::verify($snapshot, sodium_crypto_sign_publickey($kp)));
        self::assertNull($snapshot->payload['features']['api.access']['limit_minor']);
        self::assertArrayHasKey('42', $snapshot->payload['features']);
    }

    public function test_pr3_pr4_pr5_pr6_spillover_hierarchical_sublimit_capacity_and_split_phase_host_tx(): void
    {
        $this->bindPermissiveAuthority();
        [$meter, $assignment, $basis, $subject] = $this->seedAccessCatalog();
        $funding = $this->app->make(ConfigureFunding::class);
        $ledger = $this->app->make(GrantLedger::class);

        // PR-3: 3 prioritized spillover pools: pool1 (finite 30), pool2 (capacity 50), pool3 (finite 100).
        $pool1 = $this->createPool('spill-1', $meter, PoolMode::FiniteGrants);
        $pool2 = $this->createPool('spill-2', $meter, PoolMode::Capacity, '50');
        $pool3 = $this->createPool('spill-3', $meter, PoolMode::FiniteGrants);

        $this->issueGrant($pool1, 'g1', '30');
        $this->issueGrant($pool3, 'g3', '100');

        // PR-5: PoolMode::Capacity remaining() check.
        $capRem = $ledger->remaining(self::SPACE, $pool2, CommandJournal::now($this->db));
        self::assertSame(PoolMode::Capacity, $capRem['mode']);
        self::assertSame('50', $capRem['available']);

        // PR-4: Hierarchical coveragePath bindings: org (sublimit 200) -> org.dept_1 (sublimit 90) -> org.dept_1.team_a (spillover binding).
        $bindOrg = [$assignment, $basis, 'org', $subject, $meter, $pool1, $this->start, null, 'org', '200', $this->calendar];
        self::assertSame(CommandResultCode::Succeeded, $funding->bindPool($this->proof(ConfigureFunding::BIND_POOL, 'b-org', 'b-org', ConfigureFunding::bindingInput(...$bindOrg)), 0, ...$bindOrg)->resultCode);

        $bindDept = [$assignment, $basis, 'org.dept_1', $subject, $meter, $pool1, $this->start, null, 'org.dept_1', '90', $this->calendar];
        self::assertSame(CommandResultCode::Succeeded, $funding->bindPool($this->proof(ConfigureFunding::BIND_POOL, 'b-dept', 'b-dept', ConfigureFunding::bindingInput(...$bindDept)), 0, ...$bindDept)->resultCode);

        $bindTeam = [$assignment, $basis, 'org.dept_1.team_a', $subject, $meter, $pool1, $this->start, null, null, null, null, [$pool2, $pool3]];
        self::assertSame(CommandResultCode::Succeeded, $funding->bindPool($this->proof(ConfigureFunding::BIND_POOL, 'b-team', 'b-team', ConfigureFunding::bindingInput(...$bindTeam)), 0, ...$bindTeam)->resultCode);

        $this->db->table('trf_stream_windows')->insert([
            'space_id' => self::SPACE, 'id' => (string) Str::uuid(), 'export_partition' => 'main', 'period_ref' => 'p1',
            'starts_at' => CatalogStore::timestamp($this->start), 'ends_at' => CatalogStore::timestamp($this->start->modify('+5 days')),
            'basis_refs' => CanonicalJson::encode([$basis]),
        ]);

        // PR-6: Split-phase prepareReserve -> executePreparedReserve inside host transaction (first test rollback, then commit).
        $reserve = $this->app->make(ReserveUsage::class);
        $settle = $this->app->make(SettleUsage::class);
        $dispatch = $this->app->make(DispatchReservation::class);
        $query = new AccessQuery(new Ref('tariffler', 'space', self::SPACE), $subject, $subject, 'tokens', coveragePath: 'org.dept_1.team_a');

        // PR-4 negative check: requesting 100 when org.dept_1 hierarchical sublimit is 90 cannot exceed 90.
        $overId = $this->commandIdentity($query, ReserveUsage::ACTION, 'res-over', ReserveUsage::input($query, $meter, '100'));
        $overRes = $reserve->reserve($overId, $query, $meter, '100');
        self::assertSame('overage_not_permitted', $overRes->reason);

        $identityRb = $this->commandIdentity($query, ReserveUsage::ACTION, 'res-rb', ReserveUsage::input($query, $meter, '90'));
        $preparedRb = $reserve->prepareReserve($identityRb, $query, $meter, '90');

        // Host transaction rollback must roll back Tariffler reservation atomically.
        $this->db->beginTransaction();
        $rbReceipt = $reserve->executePreparedReserve($this->db, $preparedRb);
        self::assertSame(CommandResultCode::Succeeded, $rbReceipt->command->resultCode, (string) $rbReceipt->reason);
        self::assertSame('90', $rbReceipt->includedMax);
        $this->db->rollBack();
        self::assertSame(0, $this->db->table('trf_reservations')->count());

        // Host transaction commit: reserves 90 across pool1 (30) -> pool2 (50 capacity) -> pool3 (10)!
        $identity = $this->commandIdentity($query, ReserveUsage::ACTION, 'res-commit', ReserveUsage::input($query, $meter, '90'));
        $prepared = $reserve->prepareReserve($identity, $query, $meter, '90');
        $this->db->beginTransaction();
        $res = $reserve->executePreparedReserve($this->db, $prepared);
        $this->db->commit();

        self::assertSame(CommandResultCode::Succeeded, $res->command->resultCode, (string) $res->reason);
        self::assertSame('90', $res->includedMax);
        $parts = $this->db->table('trf_reservation_parts')->where('reservation_id', $res->reservationId)->orderBy('ordinal')->get()->all();
        self::assertCount(3, $parts);
        self::assertSame([$pool1, $pool2, $pool3], array_column($parts, 'pool_id'));
        self::assertSame(['30', '50', '10'], array_column($parts, 'included_max'));
        self::assertSame([1, 2, 3], array_column($parts, 'rank'));
        self::assertSame(['primary_included', 'secondary_topup', 'secondary_topup'], array_column($parts, 'role'));
        foreach ($parts as $part) {
            self::assertCount(2, json_decode($part->ancestor_binding_window_ids, true, flags: JSON_THROW_ON_ERROR));
            if ($part->grant_id !== null) {
                self::assertNotNull($part->grant_expires_at);
                self::assertSame('v1', $part->grant_version);
            }
        }
        // Change the live chain before settlement. The reservation still consumes its original grants.
        $this->db->table('trf_pool_binding_pools')->where('rank', 3)->delete();

        // Dispatch and split-phase prepareCommit -> executePreparedCommit inside host transaction.
        $dispInput = DispatchReservation::input($query, $res->reservationId, 1, 1, 'att-1');
        $dispId = $this->commandIdentity($query, DispatchReservation::AUTHORIZE, 'disp-1', $dispInput);
        $disp = $dispatch->authorizeDispatch($dispId, $query, $res->reservationId, 1, 1, 'att-1');
        self::assertTrue($disp->dispatchAuthorized);

        $now = CommandJournal::now($this->db);
        $fact = new UsageFact(new Ref('acme', 'source', 'app'), 'fact-1', 'att-1', $meter, 'token', '85', $this->start, $now, new Ref('acme', 'ev', 'u1'), workRef: 'res-commit');
        $commitInput = SettleUsage::settleInput($query, $res->reservationId, $fact);
        $commitId = $this->commandIdentity($query, SettleUsage::SETTLE, 'settle-1', $commitInput);
        $preparedCommit = $settle->prepareCommit($commitId, $query, $res->reservationId, $fact);

        $this->db->beginTransaction();
        $settled = $settle->executePreparedCommit($this->db, $preparedCommit);
        $this->db->commit();

        self::assertSame(CommandResultCode::Succeeded, $settled->command->resultCode);
        self::assertSame('85', $settled->included);
        self::assertSame([], $this->app->make(VerifyProjections::class)->verify(self::SPACE));
    }

    public function test_single_pool_upgrade_and_deferred_primary_constraints(): void
    {
        [$meter, $assignment, $basis, $subject] = $this->seedAccessCatalog();
        $pool = $this->createPool('included', $meter, PoolMode::FiniteGrants);
        $topup = $this->createPool('topup', $meter, PoolMode::FiniteGrants);
        $args = [$assignment, $basis, 'direct', $subject, $meter, $pool, $this->start, null, 'limit', '80', $this->calendar];
        $receipt = $this->app->make(ConfigureFunding::class)->bindPool(
            $this->proof(ConfigureFunding::BIND_POOL, 'direct', 'direct', ConfigureFunding::bindingInput(...$args)), 0, ...$args);
        self::assertSame(CommandResultCode::Succeeded, $receipt->resultCode);
        $binding = $this->db->table('trf_pool_bindings')->sole()->id;
        $chain = $this->db->table('trf_pool_binding_pools')->where('binding_id', $binding);
        $migration = require dirname(__DIR__, 2).'/packages/quotas/database/migrations/2026_12_02_000001_add_spillover_hierarchical_cadence_capacity.php';
        $this->app->make('migrator')->usingConnection('pgsql', function () use ($migration, $chain): void {
            $this->db->transaction(fn () => $migration->down());
            $chain->delete();
            $this->db->transaction(fn () => $migration->up());
        });
        $primary = (clone $chain)->sole();
        self::assertSame([$pool, 1, 'primary_included', 'limit'], [$primary->pool_id, $primary->rank, $primary->role, $primary->sublimit_key]);

        $row = ['space_id' => self::SPACE, 'binding_id' => $binding, 'rank' => 2, 'pool_id' => $topup, 'role' => 'secondary_topup'];
        foreach ([
            ['23514', fn () => (clone $chain)->delete()],
            ['23514', fn () => $this->db->table('trf_pool_binding_pools')->insert(array_replace($row, ['role' => 'primary_included']))],
            ['23503', fn () => $this->db->table('trf_pool_binding_pools')->insert(array_replace($row, ['space_id' => (string) Str::uuid(), 'meter_id' => $meter]))],
        ] as [$state, $invalid]) {
            try {
                $this->db->transaction($invalid);
                self::fail('A malformed active pool chain was committed.');
            } catch (\PDOException $e) {
                self::assertTrue(CommandJournal::hasSqlState($e, $state), $e->getMessage());
            }
            self::assertSame($pool, (clone $chain)->sole()->pool_id);
        }
        $this->db->transaction(function () use ($chain, $row, $pool): void {
            (clone $chain)->delete();
            $this->db->table('trf_pool_binding_pools')->insert([
                array_replace($row, ['rank' => 1, 'role' => 'primary_included']),
                array_replace($row, ['pool_id' => $pool]),
            ]);
        });
        self::assertSame([$topup, $pool], $chain->orderBy('rank')->pluck('pool_id')->all());
    }

    public function test_pr9_e2e14_partial_refund_freeze_blocks_concurrent_reserve_and_release_or_commit_works(): void
    {
        $this->bindPermissiveAuthority();
        [$meter, $assignment, $basis, $subject] = $this->seedAccessCatalog();
        $funding = $this->app->make(ConfigureFunding::class);
        $ledger = $this->app->make(GrantLedger::class);
        $reserve = $this->app->make(ReserveUsage::class);

        $pool = $this->createPool('refund-pool', $meter, PoolMode::FiniteGrants);
        $grantId = $this->issueGrant($pool, 'g-refund', '1000');

        $bind = [$assignment, $basis, 'direct', $subject, $meter, $pool, $this->start];
        self::assertSame(CommandResultCode::Succeeded, $funding->bindPool($this->proof(ConfigureFunding::BIND_POOL, 'b-ref', 'b-ref', ConfigureFunding::bindingInput(...$bind)), 0, ...$bind)->resultCode);
        $this->db->table('trf_stream_windows')->insert([
            'space_id' => self::SPACE, 'id' => (string) Str::uuid(), 'export_partition' => 'main', 'period_ref' => 'p1',
            'starts_at' => CatalogStore::timestamp($this->start), 'ends_at' => CatalogStore::timestamp($this->start->modify('+5 days')),
            'basis_refs' => CanonicalJson::encode([$basis]),
        ]);

        // Phase 1: Prepare partial refund freeze of 400 on grant (free drops 1000 -> 600).
        $evidence = new Ref('commerce', 'evidence', 'psp-refund-1');
        $freezeInput = GrantLedger::refundFreezeInput($pool, '400', 'partial_refund', $evidence);
        $freezeReceipt = $ledger->prepareRefundFreeze(
            $this->proof(GrantLedger::PREPARE_REFUND_FREEZE, $grantId, 'frz-1', $freezeInput),
            $pool, '400', 'partial_refund', $evidence,
        );
        self::assertSame(CommandResultCode::Succeeded, $freezeReceipt->resultCode);
        $freezeId = $freezeReceipt->resultRef;
        self::assertNotNull($freezeId);
        self::assertSame('600', $ledger->remaining(self::SPACE, $pool, CommandJournal::now($this->db))['available']);

        // Race check: attempting to reserve 800 while 400 is frozen fails with overage_not_permitted; reserving 600 succeeds (frozen slice untouched).
        $query = new AccessQuery(new Ref('tariffler', 'space', self::SPACE), $subject, $subject, 'tokens');
        $overId = $this->commandIdentity($query, ReserveUsage::ACTION, 'r-race-over', ReserveUsage::input($query, $meter, '800'));
        $overRes = $reserve->reserve($overId, $query, $meter, '800');
        self::assertSame('overage_not_permitted', $overRes->reason);

        $resId = $this->commandIdentity($query, ReserveUsage::ACTION, 'r-race', ReserveUsage::input($query, $meter, '600'));
        $res = $reserve->reserve($resId, $query, $meter, '600');
        self::assertSame('600', $res->includedMax);

        // Release the 600 hold, then releaseRefundFreeze() restores exact 1000 unused balance.
        $relInput = DispatchReservation::input($query, $res->reservationId, 1, 1);
        $this->app->make(DispatchReservation::class)->release(
            $this->commandIdentity($query, DispatchReservation::RELEASE, 'rel-1', $relInput),
            $query, $res->reservationId, 1, 1,
        );
        $relFreezeInput = GrantLedger::releaseFreezeInput($pool, $freezeId, 'psp_failed', $evidence);
        $released = $ledger->releaseRefundFreeze(
            $this->proof(GrantLedger::RELEASE_REFUND_FREEZE, $grantId, 'unfrz-1', $relFreezeInput),
            $pool, $freezeId, 'psp_failed', $evidence,
        );
        self::assertSame(CommandResultCode::Succeeded, $released->resultCode);
        self::assertSame('1000', $released->resultBody['free_minor']);
        self::assertSame('1000', $ledger->remaining(self::SPACE, $pool, CommandJournal::now($this->db))['available']);

        // Now hold 100 live reservation, freeze 300, and commitRefundVoidReissue() -> voids 300, reissues 600, keeps 100 live hold!
        $liveId = $this->commandIdentity($query, ReserveUsage::ACTION, 'r-live', ReserveUsage::input($query, $meter, '100'));
        $liveHold = $reserve->reserve($liveId, $query, $meter, '100');
        self::assertSame('100', $liveHold->includedMax);

        $freeze2Input = GrantLedger::refundFreezeInput($pool, '300', 'partial_refund_2', $evidence);
        $freeze2 = $ledger->prepareRefundFreeze(
            $this->proof(GrantLedger::PREPARE_REFUND_FREEZE, $grantId, 'frz-2', $freeze2Input),
            $pool, '300', 'partial_refund_2', $evidence,
        );
        self::assertSame(CommandResultCode::Succeeded, $freeze2->resultCode);

        $effAt = CommandJournal::now($this->db);
        $commitInput = GrantLedger::commitRefundInput($pool, $freeze2->resultRef, null, $effAt, 'psp_refund_confirmed', $evidence);
        $committed = $ledger->commitRefundVoidReissue(
            $this->proof(GrantLedger::COMMIT_REFUND_VOID_REISSUE, $grantId, 'cfrz-2', $commitInput),
            $pool, $freeze2->resultRef, null, $effAt, 'psp_refund_confirmed', $evidence,
        );
        self::assertSame(CommandResultCode::Succeeded, $committed->resultCode);
        self::assertSame('300', $committed->resultBody['refunded_minor']);
        self::assertSame('600', $committed->resultBody['reissued_minor']);
        self::assertSame('600', $ledger->remaining(self::SPACE, $pool, CommandJournal::now($this->db))['available']);

        // The 100 live hold on the voided grant still settles cleanly!
        $dispInput = DispatchReservation::input($query, $liveHold->reservationId, 1, 1, 'att-live');
        $this->app->make(DispatchReservation::class)->authorizeDispatch(
            $this->commandIdentity($query, DispatchReservation::AUTHORIZE, 'd-live', $dispInput),
            $query, $liveHold->reservationId, 1, 1, 'att-live',
        );
        $fact = new UsageFact(new Ref('acme', 'source', 'app'), 'f-live', 'att-live', $meter, 'token', '100', $this->start, CommandJournal::now($this->db), $evidence, workRef: 'r-live');
        $settled = $this->app->make(SettleUsage::class)->settle(
            $this->commandIdentity($query, SettleUsage::SETTLE, 's-live', SettleUsage::settleInput($query, $liveHold->reservationId, $fact)),
            $query, $liveHold->reservationId, $fact,
        );
        self::assertSame('100', $settled->included);
        self::assertSame([], $this->app->make(VerifyProjections::class)->verify(self::SPACE));
    }

    public function test_applicable_binding_windows_tracked_across_hold_settle_correct_release_remaining_and_d6_lock_order(): void
    {
        $this->bindPermissiveAuthority();
        [$meter, $assignment, $basis, $subject] = $this->seedAccessCatalog();
        $funding = $this->app->make(ConfigureFunding::class);
        $reserve = $this->app->make(ReserveUsage::class);
        $settle = $this->app->make(SettleUsage::class);
        $correct = $this->app->make(CorrectUsage::class);
        $dispatch = $this->app->make(DispatchReservation::class);
        $read = $this->app->make(ReadUsage::class);

        $pool1 = $this->createPool('bw-p1', $meter, PoolMode::FiniteGrants);
        $pool2 = $this->createPool('bw-p2', $meter, PoolMode::Capacity, '50');
        $pool3 = $this->createPool('bw-p3', $meter, PoolMode::FiniteGrants);
        $this->issueGrant($pool1, 'bw-g1', '20');
        $this->issueGrant($pool3, 'bw-g3', '100');

        // Ancestors: org (120) -> org.dept_1 (90) -> org.dept_1.team_a (75, spillover [pool1, pool2, pool3]).
        $bindOrg = [$assignment, $basis, 'org', $subject, $meter, $pool1, $this->start, null, 'org', '120', $this->calendar];
        self::assertSame(CommandResultCode::Succeeded, $funding->bindPool($this->proof(ConfigureFunding::BIND_POOL, 'bw-org', 'bw-org', ConfigureFunding::bindingInput(...$bindOrg)), 0, ...$bindOrg)->resultCode);

        $bindDept = [$assignment, $basis, 'org.dept_1', $subject, $meter, $pool1, $this->start, null, 'org.dept_1', '90', $this->calendar];
        self::assertSame(CommandResultCode::Succeeded, $funding->bindPool($this->proof(ConfigureFunding::BIND_POOL, 'bw-dept', 'bw-dept', ConfigureFunding::bindingInput(...$bindDept)), 0, ...$bindDept)->resultCode);

        $bindTeam = [$assignment, $basis, 'org.dept_1.team_a', $subject, $meter, $pool1, $this->start, null, 'org.dept_1.team_a', '75', $this->calendar, [$pool2, $pool3]];
        self::assertSame(CommandResultCode::Succeeded, $funding->bindPool($this->proof(ConfigureFunding::BIND_POOL, 'bw-team', 'bw-team', ConfigureFunding::bindingInput(...$bindTeam)), 0, ...$bindTeam)->resultCode);

        $bindSibling = [$assignment, $basis, 'org.dept_1.team_b', $subject, $meter, $pool3, $this->start];
        self::assertSame(CommandResultCode::Succeeded, $funding->bindPool($this->proof(ConfigureFunding::BIND_POOL, 'bw-sib', 'bw-sib', ConfigureFunding::bindingInput(...$bindSibling)), 0, ...$bindSibling)->resultCode);

        $this->db->table('trf_stream_windows')->insert([
            'space_id' => self::SPACE, 'id' => (string) Str::uuid(), 'export_partition' => 'main', 'period_ref' => 'p1',
            'starts_at' => CatalogStore::timestamp($this->start), 'ends_at' => CatalogStore::timestamp($this->start->modify('+5 days')),
            'basis_refs' => CanonicalJson::encode([$basis]),
        ]);

        $now = CommandJournal::now($this->db);
        $queryTeam = new AccessQuery(new Ref('tariffler', 'space', self::SPACE), $subject, $subject, 'tokens', coveragePath: 'org.dept_1.team_a');
        $querySib = new AccessQuery(new Ref('tariffler', 'space', self::SPACE), $subject, $subject, 'tokens', coveragePath: 'org.dept_1.team_b');

        // ReadUsage::remaining() with explicit $at preserves coveragePath, includes spillover (170), and caps by tightest sublimit (75).
        $remBefore = $read->remaining($queryTeam, $meter, $now);
        self::assertSame('170', $remBefore['eligible']);
        self::assertSame('75', $remBefore['available']);
        self::assertSame('75', $remBefore['monthly_remaining']);

        $changeFrom = $now->modify('+1 day');
        $changeUntil = $now->modify('+2 days');
        $replacement = [$assignment, $basis, 'org.dept_1.team_a', $subject, $meter, $pool1, $changeFrom, $changeUntil, 'org.dept_1.team_a', '75', $this->calendar];
        $proof = $this->proof(ConfigureFunding::BIND_POOL, 'bw-team', 'bw-team-future', ConfigureFunding::bindingInput(...$replacement), 1);
        self::assertSame(CommandResultCode::Succeeded, $funding->bindPool($proof, 1, ...$replacement)->resultCode);
        self::assertSame('170', $read->remaining($queryTeam, $meter, $now)['eligible']);
        self::assertSame('20', $read->remaining($queryTeam, $meter, $changeFrom)['eligible']);
        self::assertSame('170', $read->remaining($queryTeam, $meter, $changeUntil)['eligible']);
        $retained = $this->db->table('trf_pool_bindings')->where(['binding_key' => 'bw-team', 'revision' => 2])
            ->where('segment', '>', 1)->get();
        self::assertCount(2, $retained);
        foreach ($retained as $segment) {
            self::assertSame([$pool1, $pool2, $pool3], $funding->bindingPools($this->db, self::SPACE, $segment));
        }

        // Reserve 50 on team_a (draws 20 from pool1 + 30 spillover from pool2).
        // Verify single sorted ORDER BY id binding window lock pass in D6 order.
        $this->db->flushQueryLog();
        $this->db->enableQueryLog();
        $res1 = $reserve->reserve($this->commandIdentity($queryTeam, ReserveUsage::ACTION, 'bw-r1', ReserveUsage::input($queryTeam, $meter, '50')), $queryTeam, $meter, '50');
        $reserveQueries = array_column($this->db->getQueryLog(), 'query');
        $this->db->disableQueryLog();
        self::assertSame('50', $res1->includedMax);

        $bwLocks = array_values(array_filter($reserveQueries, static fn (string $sql): bool => str_contains($sql, 'trf_binding_windows') && str_contains($sql, 'for no key update')));
        self::assertCount(1, $bwLocks);
        self::assertStringContainsString('order by "ancestor" asc, "id" asc', strtolower($bwLocks[0]));

        // Every applicable window (org, dept_1, team_a) tracks the full 50 hold including spillover!
        foreach (['org', 'org.dept_1', 'org.dept_1.team_a'] as $key) {
            self::assertSame('50', $this->db->table('trf_binding_windows')->where('sublimit_key', $key)->value('held'));
        }
        self::assertSame('25', $read->remaining($queryTeam, $meter, $now)['available']);

        // A second reservation of 26 cannot exceed team_a's 75 cap via spillover pools, while 25 succeeds cleanly.
        $res2Over = $reserve->reserve($this->commandIdentity($queryTeam, ReserveUsage::ACTION, 'bw-r2-over', ReserveUsage::input($queryTeam, $meter, '26')), $queryTeam, $meter, '26');
        self::assertSame('overage_not_permitted', $res2Over->reason);
        $res2 = $reserve->reserve($this->commandIdentity($queryTeam, ReserveUsage::ACTION, 'bw-r2', ReserveUsage::input($queryTeam, $meter, '25')), $queryTeam, $meter, '25');
        self::assertSame('25', $res2->includedMax);
        self::assertSame('75', $this->db->table('trf_binding_windows')->where('sublimit_key', 'org')->value('held'));
        self::assertSame('75', $this->db->table('trf_binding_windows')->where('sublimit_key', 'org.dept_1')->value('held'));
        self::assertSame('75', $this->db->table('trf_binding_windows')->where('sublimit_key', 'org.dept_1.team_a')->value('held'));

        // Sibling team_b shares org.dept_1 (90 cap, 75 held -> 15 available).
        self::assertSame('15', $read->remaining($querySib, $meter, $now)['available']);
        $resSibFail = $reserve->reserve($this->commandIdentity($querySib, ReserveUsage::ACTION, 'bw-rsib-over', ReserveUsage::input($querySib, $meter, '20')), $querySib, $meter, '20');
        self::assertSame('overage_not_permitted', $resSibFail->reason);

        // Release res2 (25) -> all 3 windows return held 75 -> 50.
        $rel2 = $dispatch->release(
            $this->commandIdentity($queryTeam, DispatchReservation::RELEASE, 'bw-rel2', DispatchReservation::input($queryTeam, $res2->reservationId, 1, 1)),
            $queryTeam, $res2->reservationId, 1, 1,
        );
        self::assertSame(ReservationState::Released->value, $rel2->command->resultBody['state']);
        foreach (['org', 'org.dept_1', 'org.dept_1.team_a'] as $key) {
            self::assertSame('50', $this->db->table('trf_binding_windows')->where('sublimit_key', $key)->value('held'));
        }

        // Settle res1 via prepareCommit -> executePreparedCommit for 40 and verify strict D6 lock order!
        $disp1 = $dispatch->authorizeDispatch(
            $this->commandIdentity($queryTeam, DispatchReservation::AUTHORIZE, 'bw-d1', DispatchReservation::input($queryTeam, $res1->reservationId, 1, 1, 'att-1')),
            $queryTeam, $res1->reservationId, 1, 1, 'att-1',
        );
        self::assertTrue($disp1->dispatchAuthorized);
        $fact1 = new UsageFact(new Ref('acme', 'source', 'app'), 'bw-fact-1', 'att-1', $meter, 'token', '40', $this->start, $now, new Ref('commerce', 'ev', 'bw-f1'), workRef: 'bw-r1');
        $prepCommit = $settle->prepareCommit($this->commandIdentity($queryTeam, SettleUsage::SETTLE, 'bw-s1', SettleUsage::settleInput($queryTeam, $res1->reservationId, $fact1)), $queryTeam, $res1->reservationId, $fact1);

        $this->db->flushQueryLog();
        $this->db->enableQueryLog();
        $this->db->beginTransaction();
        $settled1 = $settle->executePreparedCommit($this->db, $prepCommit);
        $this->db->commit();
        $commitQueries = array_column($this->db->getQueryLog(), 'query');
        $this->db->disableQueryLog();

        self::assertSame('40', $settled1->included);
        $commitLocks = array_values(array_filter($commitQueries, static fn (string $sql): bool => str_contains($sql, 'pg_advisory_xact_lock')
            || str_contains($sql, 'for share') || str_contains($sql, 'for no key update')));
        $this->assertLockSequence($commitLocks, [
            'trf_spaces', 'trf_authority_heads', 'trf_stream_windows', 'pg_advisory_xact_lock',
            'trf_reservations', 'trf_pools', 'trf_pool_balances', 'trf_grants', 'trf_binding_windows',
        ]);

        foreach (['org', 'org.dept_1', 'org.dept_1.team_a'] as $key) {
            $win = $this->db->table('trf_binding_windows')->where('sublimit_key', $key)->sole();
            self::assertSame('0', $win->held);
            self::assertSame('40', $win->used);
        }

        // Sibling team_b consumes 45 under org.dept_1 (40 + 45 = 85 used -> only 5 left under org.dept_1's 90 cap!).
        $resSib = $reserve->reserve($this->commandIdentity($querySib, ReserveUsage::ACTION, 'bw-rsib', ReserveUsage::input($querySib, $meter, '45')), $querySib, $meter, '45');
        self::assertSame('45', $resSib->includedMax);

        // Correcting res1 up from 40 -> 50 (within res1's 50 included_max, +10 needed) is capped at +5 by ancestor org.dept_1 (85 + 5 = 90)!
        $fact2 = new UsageFact(new Ref('acme', 'source', 'app'), 'bw-fact-1', 'att-1', $meter, 'token', '50', $this->start, $now, new Ref('commerce', 'ev', 'bw-f2'), revision: 2, predecessorDigest: $settled1->digest, workRef: 'bw-r1');
        $corr2 = $correct->correct($this->commandIdentity($queryTeam, CorrectUsage::ACTION, 'bw-c2', CorrectUsage::input($queryTeam, $fact2, new Ref('commerce', 'reason', 'adj'))), $queryTeam, $fact2, new Ref('commerce', 'reason', 'adj'));
        self::assertSame('45', $corr2->included);
        self::assertSame('5', $corr2->unresolved);
        self::assertSame('45', $this->db->table('trf_binding_windows')->where('sublimit_key', 'org.dept_1.team_a')->value('used'));
        self::assertSame('45', $this->db->table('trf_binding_windows')->where('sublimit_key', 'org.dept_1')->value('used'));

        // Correcting down from 45 -> 30 releases used across all 3 windows!
        $fact3 = new UsageFact(new Ref('acme', 'source', 'app'), 'bw-fact-1', 'att-1', $meter, 'token', '30', $this->start, $now, new Ref('commerce', 'ev', 'bw-f3'), revision: 3, predecessorDigest: $corr2->digest, workRef: 'bw-r1');
        $corr3 = $correct->correct($this->commandIdentity($queryTeam, CorrectUsage::ACTION, 'bw-c3', CorrectUsage::input($queryTeam, $fact3, new Ref('commerce', 'reason', 'adj2'))), $queryTeam, $fact3, new Ref('commerce', 'reason', 'adj2'));
        self::assertSame('30', $corr3->included);
        self::assertSame('0', $corr3->unresolved);
        self::assertSame('30', $read->explain($fact3, 3, $queryTeam)['quantity']);
        self::assertSame(['reason' => 'fact_unavailable'], $read->explain($fact3, 3, $querySib));
        self::assertSame('30', $this->db->table('trf_binding_windows')->where('sublimit_key', 'org.dept_1.team_a')->value('used'));
        self::assertSame('30', $this->db->table('trf_binding_windows')->where('sublimit_key', 'org.dept_1')->value('used'));
        self::assertSame('30', $this->db->table('trf_binding_windows')->where('sublimit_key', 'org')->value('used'));

        self::assertSame([], $this->app->make(VerifyProjections::class)->verify(self::SPACE));
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function test_releasing_a_freeze_expires_the_quantity_after_grant_closure(bool $void): void
    {
        [$meter] = $this->seedAccessCatalog();
        $pool = $this->createPool('closed-pool', $meter, PoolMode::FiniteGrants);
        $grant = $this->issueGrant($pool, 'closed-grant', '100');
        $ledger = $this->app->make(GrantLedger::class);
        $evidence = new Ref('commerce', 'evidence', 'refund');
        $freeze = $ledger->prepareRefundFreeze(
            $this->proof(GrantLedger::PREPARE_REFUND_FREEZE, $grant, 'freeze', GrantLedger::refundFreezeInput($pool, '40', 'refund', $evidence)),
            $pool, '40', 'refund', $evidence,
        );
        self::assertSame(CommandResultCode::Succeeded, $freeze->resultCode);
        if ($void) {
            $at = CommandJournal::now($this->db);
            $args = [$pool, $at, 'closed', $evidence];
            $closure = $ledger->voidGrant($this->proof(GrantLedger::VOID_GRANT, $grant, 'close', GrantLedger::voidInput(...$args)), ...$args);
        } else {
            $at = $this->start->modify('+10 days');
            $closure = $ledger->expireGrant($this->proof(GrantLedger::EXPIRE_GRANT, $grant, 'close', GrantLedger::expiryInput($pool, $at)), $pool, $at);
        }
        self::assertSame(CommandResultCode::Succeeded, $closure->resultCode);

        $args = [$pool, $freeze->resultRef, 'cancelled', $evidence];
        $input = GrantLedger::releaseFreezeInput(...$args);
        foreach (['release', 'release-again'] as $key) {
            $released = $ledger->releaseRefundFreeze($this->proof(GrantLedger::RELEASE_REFUND_FREEZE, $grant, $key, $input), ...$args);
            self::assertSame(CommandResultCode::Succeeded, $released->resultCode);
            self::assertSame('0', $released->resultBody['free_minor']);
        }
        self::assertSame('100', $this->db->table('trf_grants')->where('id', $grant)->value('expired'));
        self::assertSame('100', $this->db->table('trf_pool_balances')->where('pool_id', $pool)->value('expired'));
        $movement = $this->db->table('trf_movements')->where('effect_key', 'refund_freeze_release:'.$freeze->resultRef)->sole();
        self::assertSame(['-40', '40'], [$movement->delta_frozen, $movement->delta_expired]);
        self::assertSame([], $this->app->make(VerifyProjections::class)->verify(self::SPACE));
    }

    public function test_pr9_multi_freeze_migration_source_scoped_dedup_and_overflow_atomicity(): void
    {
        $this->bindPermissiveAuthority();
        [$meter, $assignment, $basis, $subject] = $this->seedAccessCatalog();
        $funding = $this->app->make(ConfigureFunding::class);
        $ledger = $this->app->make(GrantLedger::class);
        $reserve = $this->app->make(ReserveUsage::class);

        $pool = $this->createPool('pr9-edge-pool', $meter, PoolMode::FiniteGrants);
        $grantId = $this->issueGrant($pool, 'g-multi', '1000');

        $bind = [$assignment, $basis, 'direct', $subject, $meter, $pool, $this->start];
        self::assertSame(CommandResultCode::Succeeded, $funding->bindPool($this->proof(ConfigureFunding::BIND_POOL, 'b-pr9e', 'b-pr9e', ConfigureFunding::bindingInput(...$bind)), 0, ...$bind)->resultCode);
        $this->db->table('trf_stream_windows')->insert([
            'space_id' => self::SPACE, 'id' => (string) Str::uuid(), 'export_partition' => 'main', 'period_ref' => 'p1',
            'starts_at' => CatalogStore::timestamp($this->start), 'ends_at' => CatalogStore::timestamp($this->start->modify('+5 days')),
            'basis_refs' => CanonicalJson::encode([$basis]),
        ]);

        // MAJOR #4: two independent sources with identical operation_key create separate freezes with distinct amounts.
        $ev = new Ref('commerce', 'ev', 'src-check');
        $srcA = new Ref('commerce', 'source', 'billing-a');
        $srcB = new Ref('commerce', 'source', 'billing-b');
        $inA = GrantLedger::refundFreezeInput($pool, '300', 'refund-a', $ev);
        $inB = GrantLedger::refundFreezeInput($pool, '200', 'refund-b', $ev);

        $frzA = $ledger->prepareRefundFreeze($this->proofForSource($srcA, GrantLedger::PREPARE_REFUND_FREEZE, $grantId, 'same-op-key', $inA), $pool, '300', 'refund-a', $ev);
        $frzB = $ledger->prepareRefundFreeze($this->proofForSource($srcB, GrantLedger::PREPARE_REFUND_FREEZE, $grantId, 'same-op-key', $inB), $pool, '200', 'refund-b', $ev);
        self::assertSame(CommandResultCode::Succeeded, $frzA->resultCode);
        self::assertSame(CommandResultCode::Succeeded, $frzB->resultCode);
        self::assertNotSame($frzA->resultRef, $frzB->resultRef);
        self::assertSame('500', $ledger->remaining(self::SPACE, $pool, CommandJournal::now($this->db))['available']);

        // MAJOR #3: Commit frzA (300) -> voids G1, reissues G2 with 700 granted (500 free + 200 frozen for frzB).
        $effAt = CommandJournal::now($this->db);
        $commitAIn = GrantLedger::commitRefundInput($pool, $frzA->resultRef, null, $effAt, 'commit-a', $ev);
        $committedA = $ledger->commitRefundVoidReissue($this->proofForSource($srcA, GrantLedger::COMMIT_REFUND_VOID_REISSUE, $grantId, 'commit-a', $commitAIn), $pool, $frzA->resultRef, null, $effAt, 'commit-a', $ev);
        self::assertSame(CommandResultCode::Succeeded, $committedA->resultCode);
        $g2Id = $committedA->resultBody['reissued_grant_id'];
        self::assertIsString($g2Id);
        self::assertSame('500', $ledger->remaining(self::SPACE, $pool, CommandJournal::now($this->db))['available']);

        // Releasing sibling freeze frzB later (using original grantId as proof resource) credits active G2 so full 700 is spendable!
        $relBIn = GrantLedger::releaseFreezeInput($pool, $frzB->resultRef, 'psp-failed-b', $ev);
        $releasedB = $ledger->releaseRefundFreeze($this->proofForSource($srcB, GrantLedger::RELEASE_REFUND_FREEZE, $grantId, 'rel-b', $relBIn), $pool, $frzB->resultRef, 'psp-failed-b', $ev);
        self::assertSame(CommandResultCode::Succeeded, $releasedB->resultCode);
        self::assertSame('700', $releasedB->resultBody['free_minor']);
        self::assertSame('700', $ledger->remaining(self::SPACE, $pool, CommandJournal::now($this->db))['available']);

        $query = new AccessQuery(new Ref('tariffler', 'space', self::SPACE), $subject, $subject, 'tokens');
        $spend = $reserve->reserve($this->commandIdentity($query, ReserveUsage::ACTION, 'spend-700', ReserveUsage::input($query, $meter, '700')), $query, $meter, '700');
        self::assertSame('700', $spend->includedMax);
        $dispatchRes = $this->app->make(DispatchReservation::class)->release(
            $this->commandIdentity($query, DispatchReservation::RELEASE, 'rel-spend-700', DispatchReservation::input($query, $spend->reservationId, 1, 1)),
            $query, $spend->reservationId, 1, 1,
        );
        self::assertSame(ReservationState::Released->value, $dispatchRes->command->resultBody['state']);

        // BLOCKER #2: Overflow on reissue must reject BEFORE mutating original grant, movements, pool balance, or freeze row!
        $overflowPool = $this->createPool('pr9-overflow-pool', $meter, PoolMode::FiniteGrants);
        $huge = str_repeat('9', 38);
        $hugeGrant = $this->issueGrant($overflowPool, 'g-huge', $huge);
        $frzHugeIn = GrantLedger::refundFreezeInput($overflowPool, '100', 'freeze-huge', $ev);
        $frzHuge = $ledger->prepareRefundFreeze($this->proof(GrantLedger::PREPARE_REFUND_FREEZE, $hugeGrant, 'frz-huge', $frzHugeIn), $overflowPool, '100', 'freeze-huge', $ev);
        self::assertSame(CommandResultCode::Succeeded, $frzHuge->resultCode);

        $beforeGrant = $this->db->table('trf_grants')->where('id', $hugeGrant)->sole();
        $beforeBalance = $this->db->table('trf_pool_balances')->where('pool_id', $overflowPool)->sole();
        $beforeMoves = $this->db->table('trf_movements')->where('pool_id', $overflowPool)->count();

        $commitHugeIn = GrantLedger::commitRefundInput($overflowPool, $frzHuge->resultRef, null, $effAt, 'overflow', $ev);
        $overflowReceipt = $ledger->commitRefundVoidReissue(
            $this->proof(GrantLedger::COMMIT_REFUND_VOID_REISSUE, $hugeGrant, 'c-huge', $commitHugeIn),
            $overflowPool, $frzHuge->resultRef, null, $effAt, 'overflow', $ev,
        );
        self::assertSame(CommandResultCode::Rejected, $overflowReceipt->resultCode);
        self::assertSame('quantity_overflow', $overflowReceipt->resultBody['reason']);

        $afterGrant = $this->db->table('trf_grants')->where('id', $hugeGrant)->sole();
        $afterBalance = $this->db->table('trf_pool_balances')->where('pool_id', $overflowPool)->sole();
        $afterFreeze = $this->db->table('trf_grant_freezes')->where('id', $frzHuge->resultRef)->sole();
        self::assertSame($beforeGrant->frozen, $afterGrant->frozen);
        self::assertSame($beforeGrant->expired, $afterGrant->expired);
        self::assertNull($afterGrant->voided_at);
        self::assertSame($beforeBalance->granted, $afterBalance->granted);
        self::assertSame($beforeBalance->frozen, $afterBalance->frozen);
        self::assertSame($beforeBalance->expired, $afterBalance->expired);
        self::assertSame('frozen', $afterFreeze->state);
        self::assertSame($beforeMoves, $this->db->table('trf_movements')->where('pool_id', $overflowPool)->count());

        self::assertSame([], $this->app->make(VerifyProjections::class)->verify(self::SPACE));
    }

    /**
     * @param  list<string>  $sql
     * @param  list<string>  $targets
     */
    private function assertLockSequence(array $sql, array $targets): void
    {
        $position = -1;
        foreach ($targets as $target) {
            $needle = $target === 'pg_advisory_xact_lock' ? 'pg_advisory_xact_lock' : '"'.self::PREFIX.$target.'"';
            $matches = array_keys(array_filter($sql, static fn (string $statement): bool => str_contains($statement, $needle)));
            self::assertNotEmpty($matches, "Missing lock target [$target] in:\n".implode("\n", $sql));
            self::assertGreaterThan($position, $matches[0], "Out-of-order lock [$target] in:\n".implode("\n", $sql));
            $position = $matches[0];
        }
    }

    private function proofForSource(Ref $source, string $action, string $resource, string $key, array $input, int $revision = 0): AdminProof
    {
        $actor = new Ref('commerce', 'actor', 'admin');
        $digest = AdminProof::digest($actor, $source, self::SPACE, $action, $resource, $key, $revision, $input);

        return new AdminProof($actor, $source, self::SPACE, $action, $resource, $key, $digest, $this->start->modify('+5 days'));
    }

    /** @return array{string, string, Ref, Ref} */
    private function seedAccessCatalog(): array
    {
        $planId = (string) Str::uuid();
        $featureId = (string) Str::uuid();
        $this->db->table('trf_plans')->insert(['space_id' => self::SPACE, 'id' => $planId, 'plan_key' => 'base', 'family_key' => 'core', 'title' => 'Base']);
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

        $subject = new Ref('acme', 'workspace', 'ws-1');
        $basis = new Ref('commerce', 'included-basis', 'plan');
        $evidence = new Ref('commerce', 'evidence', 'sub');
        $assignInput = AssignPlan::input($draft, $subject, $this->start, null, $evidence, fundingMode: FundingMode::Direct, includedBasis: $basis);
        $assigned = $this->app->make(AssignPlan::class)->assign(
            self::SPACE, 'a1', $draft, $subject, $this->start, null, 0, 'a1',
            $this->proof(AssignPlan::ACTION, 'a1', 'a1', $assignInput), $evidence,
            fundingMode: FundingMode::Direct, includedBasis: $basis,
        );

        $meter = (string) Str::uuid();
        $this->db->table('trf_meters')->insert([
            'space_id' => self::SPACE, 'id' => $meter, 'meter_key' => 'token', 'version' => 'v1', 'unit' => 'token',
            'scale' => 0, 'aggregation' => 'additive', 'dimension_schema' => '{}', 'handler_id' => 'tokens',
            'handler_version' => 'v1', 'digest' => str_repeat('a', 64),
        ]);

        $this->db->table('trf_authority_heads')->insert([
            [
                'space_id' => self::SPACE, 'authority_ref' => (new Ref('commerce', 'authority', 'id'))->key(),
                'stream_scope_ref' => (new Ref('commerce', 'stream', 'main'))->key(), 'head_kind' => 'stream',
                'scope_key' => AuthorityHeads::STREAM_SCOPE_KEY, 'epoch' => 1, 'observed_through' => 1,
                'proof_policy_version' => '1', 'blocked' => false, 'stream_gap' => false,
            ],
            [
                'space_id' => self::SPACE, 'authority_ref' => (new Ref('commerce', 'authority', 'id'))->key(),
                'stream_scope_ref' => (new Ref('commerce', 'stream', 'main'))->key(), 'head_kind' => 'subject',
                'scope_key' => $subject->key(), 'epoch' => 1, 'observed_through' => 1,
                'proof_policy_version' => '1', 'blocked' => false, 'stream_gap' => false,
            ],
        ]);

        return [$meter, $assigned->resultRef, $basis, $subject];
    }

    private function createPool(string $key, string $meter, PoolMode $mode, ?string $capacity = null): string
    {
        $args = [new Ref('acme', 'owner', $key), $meter, $mode, $this->calendar, $capacity];
        $receipt = $this->app->make(ConfigureFunding::class)->registerPool(
            $this->proof(ConfigureFunding::REGISTER_POOL, $key, 'pool-'.$key, ConfigureFunding::poolInput(...$args)),
            ...$args,
        );
        self::assertSame(CommandResultCode::Succeeded, $receipt->resultCode);

        return $receipt->resultRef;
    }

    private function issueGrant(string $pool, string $occ, string $qty): string
    {
        $args = [$occ, new Ref('acme', 'owner', 'ws-1'), 'v1', $qty, $this->start, $this->start->modify('+10 days'), new Ref('commerce', 'ev', $occ)];
        $receipt = $this->app->make(GrantLedger::class)->issueGrant(
            $this->proof(GrantLedger::ISSUE_GRANT, $pool, 'issue-'.$occ, GrantLedger::issueInput(...$args)),
            ...$args,
        );
        self::assertSame(CommandResultCode::Succeeded, $receipt->resultCode);

        return $receipt->resultRef;
    }

    private function commandIdentity(AccessQuery $query, string $action, string $key, array $input): CommandIdentity
    {
        $identity = CommandIdentity::fromPayload($query->space, new Ref('acme', 'source', 'app'), $action, $key, $input);
        $this->operationDigests[$action.':'.$key] = $identity->inputDigest;

        return $identity;
    }

    private function bindPermissiveAuthority(): void
    {
        $test = $this;
        $this->app->instance(AuthorityVerifier::class, new class($test) implements AuthorityVerifier
        {
            public function __construct(private readonly UpstreamContractsPostgresTest $test) {}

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

    public function digestFor(string $action, string $operationKey): ?string
    {
        return $this->operationDigests[$action.':'.$operationKey] ?? null;
    }

    private function proof(string $action, string $resource, string $key, array $input, int $revision = 0): AdminProof
    {
        $actor = new Ref('commerce', 'actor', 'admin');
        $source = new Ref('commerce', 'source', 'admin');
        $digest = AdminProof::digest($actor, $source, self::SPACE, $action, $resource, $key, $revision, $input);

        return new AdminProof($actor, $source, self::SPACE, $action, $resource, $key, $digest, $this->start->modify('+5 days'));
    }
}
