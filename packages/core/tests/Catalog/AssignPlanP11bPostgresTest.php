<?php

declare(strict_types=1);

namespace Tariffler\Tests\Catalog;

use DateTimeImmutable;
use Illuminate\Database\Migrations\Migrator;
use Illuminate\Database\PostgresConnection;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Str;
use Orchestra\Testbench\TestCase;
use Packman\Plugins\Laravel\PluginsServiceProvider;
use Tariffler\Core\Catalog\AssignPlan;
use Tariffler\Core\Catalog\BuiltinFeatureEvaluator;
use Tariffler\Core\Catalog\PublishPlanVersion;
use Tariffler\Core\Catalog\RetirePlanVersion;
use Tariffler\Core\Data\AdminProof;
use Tariffler\Core\Data\CatalogResult;
use Tariffler\Core\Data\CommandIdentity;
use Tariffler\Core\Data\Ref;
use Tariffler\Core\Database\CentralConnection;
use Tariffler\Core\Enums\CommandResultCode;
use Tariffler\Core\Enums\FeatureKind;
use Tariffler\Core\Enums\FundingMode;
use Tariffler\Core\Enums\RuleState;
use Tariffler\Core\Storage\CatalogStore;
use Tariffler\Core\Storage\CommandJournal;
use Tariffler\Core\TarifflerServiceProvider;

final class AssignPlanP11bPostgresTest extends TestCase
{
    private const string PREFIX = 'app_';

    private const string SPACE = 'e11b0000-0000-4000-8000-000000000001';

    private const string V1 = 'e11b0000-0000-4000-8000-000000000011';

    private const string V2 = 'e11b0000-0000-4000-8000-000000000012';

    private const string V3 = 'e11b0000-0000-4000-8000-000000000013';

    private const string DRAFT = 'e11b0000-0000-4000-8000-000000000014';

    private CatalogStore $store;

    private PostgresConnection $database;

    private PostgresConnection $primary;

    private string $schema;

    private Ref $actor;

    private Ref $source;

    private Ref $subject;

    private Ref $evidence;

    private string $plan;

    protected function getPackageProviders($app): array
    {
        return [PluginsServiceProvider::class, TarifflerServiceProvider::class];
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->store = $this->app->make(CatalogStore::class);
        $this->database = $this->store->connection();
        $this->primary = CentralConnection::database(direct: true);
        $this->app->make(Migrator::class)->path(dirname(__DIR__, 2).'/database/migrations');
        $this->database->transaction(function (): void {
            $this->database->select('SELECT pg_advisory_xact_lock(hashtext(?))', ['tariffler.catalog.btree_gist']);
            $this->database->statement('CREATE EXTENSION IF NOT EXISTS btree_gist WITH SCHEMA public');
        });
        $this->schema = 'trf_p11b_'.bin2hex(random_bytes(8));
        $this->database->statement("CREATE SCHEMA {$this->schema}");
        foreach ([$this->database, $this->primary] as $connection) {
            $connection->setTablePrefix(self::PREFIX);
            $connection->selectOne("SELECT set_config('search_path', ?, false)", [$this->schema], false);
        }
        $this->app['config']->set('tariffler.lock_timeout_ms', 10000);
        Artisan::call('migrate', ['--database' => $this->database->getName(), '--force' => true]);
        $this->actor = new Ref('commerce', 'operator', 'catalog-admin');
        $this->source = new Ref('commerce', 'command-source', 'test');
        $this->subject = new Ref('acme', 'school', 'school-A');
        $this->evidence = new Ref('commerce', 'evidence', 'approval');
        $this->database->table('trf_spaces')->insert([
            'id' => self::SPACE,
            'seller_namespace' => 'commerce',
            'seller_type' => 'seller',
            'seller_external_id' => 'p11b',
            'environment' => 'test',
            'namespace' => 'default',
            'space_key' => 'space-p11b',
        ]);
        $this->plan = (string) Str::uuid();
        $this->database->table('trf_plans')->insert([
            'space_id' => self::SPACE, 'id' => $this->plan, 'plan_key' => 'pro', 'family_key' => 'main', 'title' => 'Pro',
        ]);
    }

    protected function tearDown(): void
    {
        try {
            if (isset($this->schema)) {
                $this->database->statement("DROP SCHEMA IF EXISTS {$this->schema} CASCADE");
            }
        } finally {
            parent::tearDown();
        }
    }

    public function test_p11b_assign_window_boundaries_interrupt_rollback_replay_and_conflict(): void
    {
        $feature = $this->seedFeature('seats');
        $v1 = $this->publishVersion(1, self::V1, $feature, '10', 'pub-v1');
        self::assertSame(1, $v1->policyEpoch);

        $from = new DateTimeImmutable('2026-04-10T00:00:00Z');
        $until = new DateTimeImmutable('2026-04-20T00:00:00Z');
        $assigner = $this->app->make(AssignPlan::class);
        $journal = $this->app->make(CommandJournal::class);
        $input = AssignPlan::input(self::V1, $this->subject, $from, $until, $this->evidence, 'site-1', 'site', 0, FundingMode::None);
        $expectedPlan = AssignPlan::planPure(
            self::SPACE, 'school-a-window', null, 'published', 0, $input,
            static fn (): string => 'e11b0000-0000-4000-8000-000000000999',
        );
        $proof = $this->assignProof('school-a-window', 'assign-april', 0, $input);
        $identity = new CommandIdentity(new Ref('tariffler', 'space', self::SPACE), $this->source, AssignPlan::ACTION, 'assign-april', $proof->inputDigest);

        // Interrupt between saving assignment rows and finalizing the journal entry.
        $this->database->unprepared(<<<SQL
            CREATE FUNCTION {$this->schema}.fail_journal_after_assign() RETURNS trigger LANGUAGE plpgsql AS \$\$
            BEGIN
                IF NEW.operation_key = 'assign-april' AND NEW.result_code = 'succeeded' THEN
                    IF NOT EXISTS (
                        SELECT 1 FROM {$this->schema}.app_trf_assignments WHERE assignment_key = 'school-a-window'
                    ) THEN
                        RAISE EXCEPTION 'expected_assignment_before_journal';
                    END IF;
                    IF NOT EXISTS (
                        SELECT 1 FROM {$this->schema}.app_trf_assignment_revisions
                        WHERE valid = '{$expectedPlan['valid']}'::tstzrange
                    ) THEN
                        RAISE EXCEPTION 'expected_segment_before_journal';
                    END IF;
                    RAISE EXCEPTION 'simulated_assign_crash_before_commit' USING ERRCODE = 'P0001';
                END IF;
                RETURN NEW;
            END;
            \$\$;
            CREATE TRIGGER trg_fail_journal_after_assign
                BEFORE UPDATE ON {$this->schema}.app_trf_commands
                FOR EACH ROW EXECUTE FUNCTION {$this->schema}.fail_journal_after_assign();
        SQL);

        try {
            $assigner->assign(self::SPACE, 'school-a-window', self::V1, $this->subject, $from, $until, 0, 'assign-april', $proof, $this->evidence, 'site-1', 'site');
            self::fail('Simulated crash before commit should have aborted.');
        } catch (QueryException $exception) {
            self::assertStringContainsString('simulated_assign_crash_before_commit', $exception->getMessage());
        } finally {
            $this->database->unprepared("DROP TRIGGER IF EXISTS trg_fail_journal_after_assign ON {$this->schema}.app_trf_commands");
            $this->database->unprepared("DROP FUNCTION IF EXISTS {$this->schema}.fail_journal_after_assign()");
        }

        // Before commit: zero assignment rows, zero segment rows, zero journal rows, epoch unchanged.
        self::assertSame(0, $this->database->table('trf_assignments')->count());
        self::assertSame(0, $this->database->table('trf_assignment_revisions')->count());
        self::assertSame(0, $this->database->table('trf_commands')->where('operation_key', 'assign-april')->count());
        self::assertSame(1, (int) $this->database->table('trf_spaces')->where('id', self::SPACE)->value('policy_epoch'));
        self::assertNull($journal->lookup($identity));

        // Retry after recovery succeeds.
        $committed = $assigner->assign(self::SPACE, 'school-a-window', self::V1, $this->subject, $from, $until, 0, 'assign-april', $proof, $this->evidence, 'site-1', 'site');
        self::assertNull($committed->rejection);
        self::assertSame(2, $committed->policyEpoch);
        self::assertNotNull($committed->resultRef);

        // Verify half-open [10, 20) April boundaries on days 9, 10, 19, 20.
        self::assertSame([], $this->versionsOn('2026-04-09T00:00:00Z', 2));
        self::assertSame([self::V1], $this->versionsOn('2026-04-10T00:00:00Z', 2));
        self::assertSame([self::V1], $this->versionsOn('2026-04-19T23:59:59Z', 2));
        self::assertSame([], $this->versionsOn('2026-04-20T00:00:00Z', 2));

        // Simulate lost response after commit: lookup on primary before retry.
        $lookup = $journal->lookup($identity);
        self::assertNotNull($lookup);
        self::assertSame(CommandResultCode::Succeeded, $lookup->resultCode);
        self::assertTrue($lookup->replayed);
        self::assertSame($committed->resultRef, $lookup->resultRef);
        self::assertSame(2, $lookup->policyEpoch);
        self::assertEquals($committed->recordedAt, $lookup->recordedAt);

        // Repeat with original key and identical body: returns exact same receipt without adding rows.
        $replayed = $assigner->assign(self::SPACE, 'school-a-window', self::V1, $this->subject, $from, $until, 0, 'assign-april', $proof, $this->evidence, 'site-1', 'site');
        self::assertNull($replayed->rejection);
        self::assertSame($lookup->resultRef, $replayed->resultRef);
        self::assertSame($lookup->policyEpoch, $replayed->policyEpoch);
        self::assertEquals($lookup->recordedAt, $replayed->recordedAt);

        // Repeat with same key and modified end date (2026-04-25): idempotency_conflict without any event or change.
        $modifiedUntil = new DateTimeImmutable('2026-04-25T00:00:00Z');
        $modifiedInput = AssignPlan::input(self::V1, $this->subject, $from, $modifiedUntil, $this->evidence, 'site-1', 'site', 0, FundingMode::None);
        $modifiedProof = $this->assignProof('school-a-window', 'assign-april', 0, $modifiedInput);
        $conflict = $assigner->assign(self::SPACE, 'school-a-window', self::V1, $this->subject, $from, $modifiedUntil, 0, 'assign-april', $modifiedProof, $this->evidence, 'site-1', 'site');
        self::assertSame('idempotency_conflict', $conflict->rejection);

        // Verify zero extra effects and preserved boundaries via old CatalogStore facade.
        self::assertSame(1, $this->database->table('trf_assignments')->count());
        self::assertSame(1, $this->database->table('trf_assignment_revisions')->count());
        self::assertSame(1, $this->database->table('trf_commands')->where('operation_key', 'assign-april')->count());
        self::assertSame(2, (int) $this->database->table('trf_spaces')->where('id', self::SPACE)->value('policy_epoch'));
        self::assertSame([self::V1], $this->versionsOn('2026-04-19T23:59:59Z', 2));
        self::assertSame([], $this->versionsOn('2026-04-20T00:00:00Z', 2));
    }

    public function test_p11b_rectify_keeps_stable_assignment_id_both_time_axes_and_rejects_stale_or_unpublished(): void
    {
        $feature = $this->seedFeature('seats');
        self::assertSame(1, $this->publishVersion(1, self::V1, $feature, '10', 'pub-v1')->policyEpoch);
        self::assertSame(2, $this->publishVersion(2, self::V2, $feature, '20', 'pub-v2')->policyEpoch);

        $assigner = $this->app->make(AssignPlan::class);
        $aprilFrom = new DateTimeImmutable('2026-04-01T00:00:00Z');
        $aprilUntil = new DateTimeImmutable('2026-05-01T00:00:00Z');
        $initialInput = AssignPlan::input(self::V1, $this->subject, $aprilFrom, $aprilUntil, $this->evidence, 'site-1', 'site');
        $initial = $assigner->assign(
            self::SPACE, 'school-a-rectify', self::V1, $this->subject, $aprilFrom, $aprilUntil, 0, 'assign-initial',
            $this->assignProof('school-a-rectify', 'assign-initial', 0, $initialInput), $this->evidence, 'site-1', 'site',
        );
        self::assertNull($initial->rejection);
        self::assertSame(3, $initial->policyEpoch);
        $assignmentId = $initial->resultRef;

        // Publishing v3 does not alter the existing assignment pinned to v1.
        self::assertSame(4, $this->publishVersion(3, self::V3, $feature, '30', 'pub-v3')->policyEpoch);
        self::assertSame([self::V1], $this->versionsOn('2026-04-15T00:00:00Z', 4));

        // Rectify [10, 20) April to v2 at epoch 5 while keeping the stable assignment_id.
        $rectifyFrom = new DateTimeImmutable('2026-04-10T00:00:00Z');
        $rectifyUntil = new DateTimeImmutable('2026-04-20T00:00:00Z');
        $rectifyInput = AssignPlan::input(self::V2, $this->subject, $rectifyFrom, $rectifyUntil, $this->evidence, 'site-1', 'site');
        $rectified = $assigner->assign(
            self::SPACE, 'school-a-rectify', self::V2, $this->subject, $rectifyFrom, $rectifyUntil, 1, 'assign-rectify',
            $this->assignProof('school-a-rectify', 'assign-rectify', 1, $rectifyInput), $this->evidence, 'site-1', 'site',
        );
        self::assertNull($rectified->rejection);
        self::assertSame(5, $rectified->policyEpoch);
        self::assertSame($assignmentId, $rectified->resultRef);

        // Old knowledge axis (epoch 3) still reads v1 on April 15; new epoch (5) reads v2 only inside [10, 20).
        $oldView = $this->store->assignmentsAt(self::SPACE, $this->subject, 'site-1', new DateTimeImmutable('2026-04-15T00:00:00Z'), 3);
        self::assertCount(1, $oldView);
        self::assertSame($assignmentId, $oldView[0]->assignment_id);
        self::assertSame(self::V1, $oldView[0]->plan_version_id);

        $newView = $this->store->assignmentsAt(self::SPACE, $this->subject, 'site-1', new DateTimeImmutable('2026-04-15T00:00:00Z'), 5);
        self::assertCount(1, $newView);
        self::assertSame($assignmentId, $newView[0]->assignment_id);
        self::assertSame(self::V2, $newView[0]->plan_version_id);

        self::assertSame([self::V1], $this->versionsOn('2026-04-09T00:00:00Z', 5));
        self::assertSame([self::V2], $this->versionsOn('2026-04-10T00:00:00Z', 5));
        self::assertSame([self::V2], $this->versionsOn('2026-04-19T23:59:59Z', 5));
        self::assertSame([self::V1], $this->versionsOn('2026-04-20T00:00:00Z', 5));

        // Stale revision rejected without mutating segments.
        $staleInput = AssignPlan::input(self::V3, $this->subject, $rectifyFrom, $rectifyUntil, $this->evidence, 'site-1', 'site');
        $stale = $assigner->assign(
            self::SPACE, 'school-a-rectify', self::V3, $this->subject, $rectifyFrom, $rectifyUntil, 1, 'assign-stale',
            $this->assignProof('school-a-rectify', 'assign-stale', 1, $staleInput), $this->evidence, 'site-1', 'site',
        );
        self::assertSame('stale_revision', $stale->rejection);

        // Draft version rejected with version_unavailable.
        $this->draft(4, self::DRAFT, $feature, '40');
        $draftInput = AssignPlan::input(self::DRAFT, $this->subject, $rectifyFrom, $rectifyUntil, $this->evidence, 'site-1', 'site');
        $draftReject = $assigner->assign(
            self::SPACE, 'school-a-rectify', self::DRAFT, $this->subject, $rectifyFrom, $rectifyUntil, 2, 'assign-draft',
            $this->assignProof('school-a-rectify', 'assign-draft', 2, $draftInput), $this->evidence, 'site-1', 'site',
        );
        self::assertSame('version_unavailable', $draftReject->rejection);

        // Retired version rejected with version_unavailable.
        $v3Rev = (int) $this->database->table('trf_plan_versions')->where('id', self::V3)->value('draft_revision');
        $retirer = $this->app->make(RetirePlanVersion::class);
        self::assertNull($retirer->retire(
            self::SPACE, self::V3, $v3Rev, 'retire-v3',
            new AdminProof(
                $this->actor, $this->source, self::SPACE, RetirePlanVersion::ACTION, self::V3, 'retire-v3',
                AdminProof::digest($this->actor, $this->source, self::SPACE, RetirePlanVersion::ACTION, self::V3, 'retire-v3', $v3Rev, []),
                new DateTimeImmutable('+5 minutes'),
            ),
        )->rejection);
        $retiredReject = $assigner->assign(
            self::SPACE, 'school-a-rectify', self::V3, $this->subject, $rectifyFrom, $rectifyUntil, 2, 'assign-retired',
            $this->assignProof('school-a-rectify', 'assign-retired', 2, $staleInput), $this->evidence, 'site-1', 'site',
        );
        self::assertSame('version_unavailable', $retiredReject->rejection);

        // Segments unchanged after all three rejections.
        self::assertSame([self::V2], $this->versionsOn('2026-04-15T00:00:00Z', 6));
    }

    /** @return list<string> */
    private function versionsOn(string $at, int $epoch): array
    {
        return array_map(
            static fn ($row): string => $row->plan_version_id,
            $this->store->assignmentsAt(self::SPACE, $this->subject, 'site-1', new DateTimeImmutable($at), $epoch),
        );
    }

    private function seedFeature(string $key): string
    {
        $id = (string) Str::uuid();
        $this->database->table('trf_features')->insert([
            'space_id' => self::SPACE,
            'id' => $id,
            'feature_key' => $key,
            'definition_version' => 1,
            'kind' => FeatureKind::Metered->value,
            'requires_context' => false,
            'handler_id' => BuiltinFeatureEvaluator::ID,
            'handler_version' => BuiltinFeatureEvaluator::VERSION,
            'config_schema_ref' => json_encode(['id' => $key], JSON_THROW_ON_ERROR),
            'config_schema_version' => '1',
        ]);

        return $id;
    }

    private function draft(int $version, string $id, string $featureId, string $limitMinor): void
    {
        $this->database->table('trf_plan_versions')->insert([
            'space_id' => self::SPACE, 'id' => $id, 'plan_id' => $this->plan, 'version' => $version,
        ]);
        $this->store->insertTerms($this->database, [[
            'space_id' => self::SPACE,
            'id' => (string) Str::uuid(),
            'version_id' => $id,
            'feature_id' => $featureId,
            'feature_key' => 'seats',
            'rule_state' => RuleState::Limited->value,
            'limit_minor' => $limitMinor,
            'meter_policy_ref' => null,
            'params_json' => null,
            'schema_version' => null,
            'override_policy' => 'forbidden',
            'origin_version_id' => $id,
        ]]);
    }

    private function publishVersion(int $version, string $id, string $featureId, string $limitMinor, string $operationKey): CatalogResult
    {
        $this->draft($version, $id, $featureId, $limitMinor);
        $publisher = $this->app->make(PublishPlanVersion::class);
        $rev = (int) $this->database->table('trf_plan_versions')->where('id', $id)->value('draft_revision');
        $input = $publisher->input(self::SPACE, $id);
        $proof = new AdminProof(
            $this->actor, $this->source, self::SPACE, PublishPlanVersion::ACTION, $id, $operationKey,
            AdminProof::digest($this->actor, $this->source, self::SPACE, PublishPlanVersion::ACTION, $id, $operationKey, $rev, $input),
            new DateTimeImmutable('+5 minutes'),
        );

        return $publisher->publish(self::SPACE, $id, $rev, $operationKey, $proof);
    }

    /** @param array<string, mixed> $input */
    private function assignProof(string $assignmentKey, string $operationKey, int $expectedRevision, array $input): AdminProof
    {
        $digest = AdminProof::digest(
            $this->actor, $this->source, self::SPACE, AssignPlan::ACTION, $assignmentKey, $operationKey, $expectedRevision, $input,
        );

        return new AdminProof($this->actor, $this->source, self::SPACE, AssignPlan::ACTION, $assignmentKey, $operationKey, $digest, new DateTimeImmutable('+5 minutes'));
    }
}
