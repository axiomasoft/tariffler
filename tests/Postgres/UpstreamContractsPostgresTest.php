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
use Tariffler\Core\Access\AuthorityHeads;
use Tariffler\Core\Access\DecideAccess;
use Tariffler\Core\Access\SignedSnapshotExporter;
use Tariffler\Core\Catalog\AssignPlan;
use Tariffler\Core\Catalog\BuiltinFeatureEvaluator;
use Tariffler\Core\Catalog\PublishPlanVersion;
use Tariffler\Core\Contracts\AuthorityVerifier;
use Tariffler\Core\Contracts\FeatureEvaluator;
use Tariffler\Core\Data\AccessQuery;
use Tariffler\Core\Data\AdminProof;
use Tariffler\Core\Data\AuthorityEvidence;
use Tariffler\Core\Data\AuthorityProof;
use Tariffler\Core\Data\CanonicalJson;
use Tariffler\Core\Data\CommandIdentity;
use Tariffler\Core\Data\FeatureEvaluation;
use Tariffler\Core\Data\PlanTermView;
use Tariffler\Core\Data\Ref;
use Tariffler\Core\Data\SubjectRef;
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
        Config::set('database.default', 'sqlite');
        $this->db = CentralConnection::database();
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
        $extensions->method('resolve')->willReturn([]);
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
        $draft = $this->app->make(CatalogStore::class)->createDraft(self::SPACE, $planId, 1, terms: [
            'seats.limit' => ['featureId' => $f1, 'ruleState' => RuleState::Limited, 'limitMinor' => '25', 'overridePolicy' => OverridePolicy::Forbidden],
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

        $decide = $this->app->make(DecideAccess::class);
        $subject = new SubjectRef(new Ref('tariffler', 'space', self::SPACE), $subjectRef);
        $batch = $decide->decideMany($subject, ['seats.limit', 'api.access', 'missing.feature']);

        self::assertTrue($batch->allows('seats.limit'));
        self::assertTrue($batch->allows('api.access'));
        self::assertFalse($batch->allows('missing.feature'));
        self::assertSame(['seat_cap' => 25, 'region' => 'eu'], $batch->get('seats.limit')?->attributes);
        self::assertNull($batch->get('api.access')?->limitMinor);

        $kp = sodium_crypto_sign_keypair();
        $exporter = new SignedSnapshotExporter($decide);
        $snapshot = $exporter->exportBatch(
            $subject,
            ['seats.limit', 'api.access'],
            'kid-pg',
            sodium_crypto_sign_secretkey($kp),
            $this->start->modify('+3 days'),
        );
        self::assertTrue(SignedSnapshotExporter::verify($snapshot, sodium_crypto_sign_publickey($kp)));
        self::assertNull($snapshot->payload['features']['api.access']['limit_minor']);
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
