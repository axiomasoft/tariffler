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
use Symfony\Component\Process\InputStream;
use Symfony\Component\Process\Process;
use Tariffler\Core\Catalog\AssignPlan;
use Tariffler\Core\Catalog\BuiltinFeatureEvaluator;
use Tariffler\Core\Catalog\CompileTerms;
use Tariffler\Core\Catalog\PublishPlanVersion;
use Tariffler\Core\Catalog\RetirePlanVersion;
use Tariffler\Core\Data\AdminProof;
use Tariffler\Core\Data\CatalogResult;
use Tariffler\Core\Data\CommandIdentity;
use Tariffler\Core\Data\Ref;
use Tariffler\Core\Database\CentralConnection;
use Tariffler\Core\Enums\CommandResultCode;
use Tariffler\Core\Enums\FeatureKind;
use Tariffler\Core\Enums\RuleState;
use Tariffler\Core\Storage\CatalogStore;
use Tariffler\Core\Storage\CommandJournal;
use Tariffler\Core\TarifflerServiceProvider;

final class PublishPlanVersionJ7PostgresTest extends TestCase
{
    private const string PREFIX = 'app_';

    private const string SPACE = 'e11a0000-0000-4000-8000-000000000001';

    private const string V1 = 'e11a0000-0000-4000-8000-000000000011';

    private const string V2 = 'e11a0000-0000-4000-8000-000000000012';

    private const string V3 = 'e11a0000-0000-4000-8000-000000000013';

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
        $this->database->setTablePrefix(self::PREFIX);
        $this->app->make(Migrator::class)->path(dirname(__DIR__, 2).'/database/migrations');
        $this->database->transaction(function (): void {
            $this->database->select('SELECT pg_advisory_xact_lock(hashtext(?))', ['tariffler.catalog.btree_gist']);
            $this->database->statement('CREATE EXTENSION IF NOT EXISTS btree_gist WITH SCHEMA public');
        });
        $this->schema = 'trf_p11a_'.bin2hex(random_bytes(8));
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
            'seller_external_id' => 'p11a',
            'environment' => 'test',
            'namespace' => 'default',
            'space_key' => 'space-p11a',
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

    public function test_j7_interrupt_between_terms_save_and_journal_rolls_back_atomically_and_matches_pure_plan(): void
    {
        $alpha = $this->seedFeature('alpha', FeatureKind::Boolean);
        $beta = $this->seedFeature('beta', FeatureKind::Metered);
        $base = $this->draft(1, self::V1, null, [
            'alpha' => ['featureId' => $alpha, 'ruleState' => RuleState::Enabled],
        ]);
        $baseRevision = (int) $this->database->table('trf_plan_versions')->where('id', $base)->value('draft_revision');
        $v1Result = $this->publish($base, 'publish-v1', $baseRevision);
        self::assertNull($v1Result->rejection);
        self::assertSame(1, $v1Result->policyEpoch);

        $draft = $this->draft(2, self::V2, $base, [
            'beta' => ['featureId' => $beta, 'ruleState' => RuleState::Limited, 'limitMinor' => '25'],
        ]);
        $this->database->table('trf_plan_versions')->where('id', $draft)->update(['draft_revision' => 3]);

        // Compute the pure plan without writing anything to the DB.
        $compiler = $this->app->make(CompileTerms::class);
        $compiled = $compiler->compile($this->database, self::SPACE, $draft, $base);
        $expectedPlan = PublishPlanVersion::planPure(
            self::SPACE, $draft, 'draft', 3, 3,
            $compiled['terms'], $compiled['digest'], '2026-12-25T10:00:00.000000Z', $this->actor->key(),
            static fn (): string => 'e11a0000-0000-4000-8000-000000000999',
        );
        self::assertCount(1, $expectedPlan['inherited_terms']);
        self::assertSame('alpha', $expectedPlan['inherited_terms'][0]['feature_key']);
        self::assertSame($base, $expectedPlan['inherited_terms'][0]['origin_version_id']);

        $publisher = $this->app->make(PublishPlanVersion::class);
        $journal = $this->app->make(CommandJournal::class);
        $input = $publisher->input(self::SPACE, $draft);
        $proof = $this->proof($draft, 'j7-atomic', 3, $input);
        $identity = new CommandIdentity(new Ref('tariffler', 'space', self::SPACE), $this->source, PublishPlanVersion::ACTION, 'j7-atomic', $proof->inputDigest);

        // Fail right when CommandJournal tries to finalize trf_commands, AFTER terms and version state were written.
        $this->database->unprepared(<<<SQL
            CREATE FUNCTION {$this->schema}.fail_journal_after_terms() RETURNS trigger LANGUAGE plpgsql AS \$\$
            BEGIN
                IF NEW.operation_key = 'j7-atomic' AND NEW.result_code = 'succeeded' THEN
                    IF NOT EXISTS (
                        SELECT 1 FROM {$this->schema}.app_trf_plan_versions
                        WHERE id = '{$draft}' AND state = 'published'
                    ) THEN
                        RAISE EXCEPTION 'expected_version_published_before_journal';
                    END IF;
                    IF (SELECT count(*) FROM {$this->schema}.app_trf_plan_terms WHERE version_id = '{$draft}') <> 2 THEN
                        RAISE EXCEPTION 'expected_full_terms_before_journal';
                    END IF;
                    RAISE EXCEPTION 'simulated_crash_before_journal_commit' USING ERRCODE = 'P0001';
                END IF;
                RETURN NEW;
            END;
            \$\$;
            CREATE TRIGGER trg_fail_journal_after_terms
                BEFORE UPDATE ON {$this->schema}.app_trf_commands
                FOR EACH ROW EXECUTE FUNCTION {$this->schema}.fail_journal_after_terms();
        SQL);

        try {
            $publisher->publish(self::SPACE, $draft, 3, 'j7-atomic', $proof);
            self::fail('Simulated crash before journal commit should have aborted.');
        } catch (QueryException $exception) {
            self::assertStringContainsString('simulated_crash_before_journal_commit', $exception->getMessage());
        } finally {
            $this->database->unprepared("DROP TRIGGER IF EXISTS trg_fail_journal_after_terms ON {$this->schema}.app_trf_commands");
            $this->database->unprepared("DROP FUNCTION IF EXISTS {$this->schema}.fail_journal_after_terms()");
        }

        // Before commit: neither published version, inherited terms, epoch bump, nor journal row exists.
        $afterCrash = $this->database->table('trf_plan_versions')->where('id', $draft)->sole();
        self::assertSame('draft', $afterCrash->state);
        self::assertNull($afterCrash->terms_digest);
        self::assertNull($afterCrash->published_at);
        self::assertSame(['beta'], $this->database->table('trf_plan_terms')->where('version_id', $draft)->pluck('feature_key')->all());
        self::assertSame(1, (int) $this->database->table('trf_spaces')->where('id', self::SPACE)->value('policy_epoch'));
        self::assertSame(0, $this->database->table('trf_commands')->where('operation_key', 'j7-atomic')->count());
        self::assertNull($journal->lookup($identity));

        // Retry with same key succeeds and matches the pure plan.
        $published = $publisher->publish(self::SPACE, $draft, 3, 'j7-atomic', $proof);
        self::assertNull($published->rejection);
        self::assertSame($draft, $published->resultRef);
        self::assertSame(2, $published->policyEpoch);

        $versionRow = $this->database->table('trf_plan_versions')->where('id', $draft)->sole();
        self::assertSame($expectedPlan['version_update']['state'], $versionRow->state);
        self::assertSame($expectedPlan['version_update']['terms_digest'], $versionRow->terms_digest);
        self::assertEquals(
            json_decode($expectedPlan['version_update']['published_by'], true, flags: JSON_THROW_ON_ERROR),
            json_decode($versionRow->published_by, true, flags: JSON_THROW_ON_ERROR),
        );

        $inheritedRows = $this->database->table('trf_plan_terms')
            ->where('version_id', $draft)
            ->where('origin_version_id', '!=', $draft)
            ->orderBy('feature_key')
            ->get()
            ->all();
        self::assertCount(count($expectedPlan['inherited_terms']), $inheritedRows);
        foreach ($expectedPlan['inherited_terms'] as $index => $planned) {
            $actual = $inheritedRows[$index];
            self::assertSame($planned['space_id'], $actual->space_id);
            self::assertSame($planned['version_id'], $actual->version_id);
            self::assertSame($planned['feature_id'], $actual->feature_id);
            self::assertSame($planned['feature_key'], $actual->feature_key);
            self::assertSame($planned['rule_state'], $actual->rule_state);
            self::assertSame($planned['limit_minor'], $actual->limit_minor);
            self::assertSame($planned['meter_policy_ref'], $actual->meter_policy_ref);
            self::assertSame($planned['override_policy'], $actual->override_policy);
            self::assertSame($planned['origin_version_id'], $actual->origin_version_id);
        }

        $receipt = $journal->lookup($identity);
        self::assertNotNull($receipt);
        self::assertSame(CommandResultCode::Succeeded, $receipt->resultCode);
        self::assertSame($expectedPlan['command_result']['result_ref'], $receipt->resultRef);
        self::assertSame(2, $receipt->policyEpoch);
        self::assertEquals($published->recordedAt, $receipt->recordedAt);
    }

    public function test_j7_concurrent_race_lost_response_lookup_replay_conflict_and_retrospective_read(): void
    {
        $alpha = $this->seedFeature('alpha', FeatureKind::Boolean);
        $beta = $this->seedFeature('beta', FeatureKind::Metered);
        $base = $this->draft(1, self::V1, null, [
            'alpha' => ['featureId' => $alpha, 'ruleState' => RuleState::Enabled],
        ]);
        $baseRevision = (int) $this->database->table('trf_plan_versions')->where('id', $base)->value('draft_revision');
        self::assertSame(1, $this->publish($base, 'j7-base', $baseRevision)->policyEpoch);

        // Existing assignment pinned to v1 before publishing v2 and retiring v1.
        $assigner = $this->app->make(AssignPlan::class);
        $from = new DateTimeImmutable('2026-04-01T00:00:00Z');
        $assignInput = AssignPlan::input($base, $this->subject, $from, null, $this->evidence, 'site-1', 'site');
        $assigned = $assigner->assign(
            self::SPACE, 'school-a-v1', $base, $this->subject, $from, null, 0, 'assign-v1',
            new AdminProof(
                $this->actor, $this->source, self::SPACE, AssignPlan::ACTION, 'school-a-v1', 'assign-v1',
                AdminProof::digest($this->actor, $this->source, self::SPACE, AssignPlan::ACTION, 'school-a-v1', 'assign-v1', 0, $assignInput),
                new DateTimeImmutable('+5 minutes'),
            ),
            $this->evidence, 'site-1', 'site',
        );
        self::assertNull($assigned->rejection);

        $contested = $this->draft(2, self::V2, $base, [
            'beta' => ['featureId' => $beta, 'ruleState' => RuleState::Limited, 'limitMinor' => '100'],
        ]);
        $independent = $this->draft(3, self::V3, $base, [
            'beta' => ['featureId' => $beta, 'ruleState' => RuleState::Limited, 'limitMinor' => '200'],
        ]);
        $this->database->table('trf_plan_versions')->whereIn('id', [$contested, $independent])->update(['draft_revision' => 3]);

        $publisher = $this->app->make(PublishPlanVersion::class);
        $journal = $this->app->make(CommandJournal::class);
        $winnerInput = $publisher->input(self::SPACE, $contested);
        $winnerProof = $this->proof($contested, 'j7-winner', 3, $winnerInput);
        $winnerIdentity = new CommandIdentity(new Ref('tariffler', 'space', self::SPACE), $this->source, PublishPlanVersion::ACTION, 'j7-winner', $winnerProof->inputDigest);

        $input = new InputStream;
        $worker = new Process([
            PHP_BINARY, __DIR__.'/Fixtures/publish-worker.php', $this->schema, self::PREFIX, self::SPACE, $contested, $independent,
        ], timeout: 20);
        $worker->setInput($input)->start();
        try {
            self::assertTrue($worker->waitUntil(static fn ($type, $bytes) => $type === Process::OUT && str_contains($bytes, "\n")), $worker->getErrorOutput());
            $session = json_decode(trim($worker->getOutput()), true, flags: JSON_THROW_ON_ERROR);
            self::assertNotSame($session['pid'], $this->database->scalar('SELECT pg_backend_pid()'));

            $this->database->beginTransaction();
            $winner = $publisher->publish(self::SPACE, $contested, 3, 'j7-winner', $winnerProof);
            self::assertNull($winner->rejection);
            self::assertSame(3, $winner->policyEpoch);
            $input->write("publish\n");
            $input->close();

            $waiting = false;
            $deadline = microtime(true) + 5;
            do {
                $worker->isRunning();
                $this->database->select('SELECT pg_stat_clear_snapshot()');
                $waiting = (bool) $this->database->scalar(
                    "SELECT EXISTS (SELECT 1 FROM pg_stat_activity WHERE pid = ? AND wait_event_type = 'Lock')",
                    [$session['pid']],
                );
                if (! $waiting) {
                    usleep(20000);
                }
            } while (! $waiting && microtime(true) < $deadline);
            self::assertTrue($waiting, $worker->getErrorOutput());
            $this->database->commit();

            self::assertSame(0, $worker->wait(), $worker->getErrorOutput());
            [, $outcomeJson] = explode("\n", trim($worker->getOutput()));
            $outcome = json_decode($outcomeJson, true, flags: JSON_THROW_ON_ERROR);
            self::assertSame('stale_revision', $outcome['rejection']);
            self::assertSame(4, $outcome['epoch']);
        } finally {
            if ($this->database->transactionLevel() > 0) {
                $this->database->rollBack();
            }
            $worker->stop(0);
        }

        // Simulate lost response after commit: recover exclusively via primary lookup before retry.
        $lookup = $journal->lookup($winnerIdentity);
        self::assertNotNull($lookup);
        self::assertSame(CommandResultCode::Succeeded, $lookup->resultCode);
        self::assertTrue($lookup->replayed);
        self::assertSame($contested, $lookup->resultRef);
        self::assertSame(3, $lookup->policyEpoch);
        self::assertEquals($winner->recordedAt, $lookup->recordedAt);

        // Retry with original key & digest returns exact same receipt without extra effects.
        $replayed = $publisher->publish(self::SPACE, $contested, 3, 'j7-winner', $winnerProof);
        self::assertNull($replayed->rejection);
        self::assertSame($lookup->resultRef, $replayed->resultRef);
        self::assertSame($lookup->policyEpoch, $replayed->policyEpoch);
        self::assertEquals($lookup->recordedAt, $replayed->recordedAt);

        // Modified body (different expected revision) with same key returns idempotency_conflict.
        $conflictRev = $publisher->publish(self::SPACE, $contested, 4, 'j7-winner', $this->proof($contested, 'j7-winner', 4, $winnerInput));
        self::assertSame('idempotency_conflict', $conflictRev->rejection);

        // Modified body (different version ID) with same key returns idempotency_conflict.
        $otherInput = $publisher->input(self::SPACE, $independent);
        $conflictVersion = $publisher->publish(self::SPACE, $independent, 3, 'j7-winner', $this->proof($independent, 'j7-winner', 3, $otherInput));
        self::assertSame('idempotency_conflict', $conflictVersion->rejection);

        // Exactly one winner receipt, one complete materialized term set (alpha inherited + beta own), no extra epochs.
        self::assertSame(1, $this->database->table('trf_commands')->where('operation_key', 'j7-winner')->count());
        self::assertSame('rejected', $this->database->table('trf_commands')->where('operation_key', 'concurrent-loser')->sole()->result_code);
        self::assertSame(['alpha', 'beta'], $this->database->table('trf_plan_terms')->where('version_id', $contested)->orderBy('feature_key')->pluck('feature_key')->all());
        self::assertSame(4, (int) $this->database->table('trf_spaces')->where('id', self::SPACE)->value('policy_epoch'));

        // Retire v1 and verify retrospective read of the retired version and pinned assignment stays intact.
        $retirer = $this->app->make(RetirePlanVersion::class);
        $retired = $retirer->retire(
            self::SPACE, $base, $baseRevision, 'retire-v1',
            new AdminProof(
                $this->actor, $this->source, self::SPACE, RetirePlanVersion::ACTION, $base, 'retire-v1',
                AdminProof::digest($this->actor, $this->source, self::SPACE, RetirePlanVersion::ACTION, $base, 'retire-v1', $baseRevision, []),
                new DateTimeImmutable('+5 minutes'),
            ),
        );
        self::assertNull($retired->rejection);
        $retiredTerms = $this->store->terms(self::SPACE, $base);
        self::assertSame(['alpha'], array_keys($retiredTerms));
        $pinned = $this->store->assignmentsAt(self::SPACE, $this->subject, 'site-1', new DateTimeImmutable('2026-04-15T00:00:00Z'), 5);
        self::assertCount(1, $pinned);
        self::assertSame($base, $pinned[0]->plan_version_id);
        self::assertSame(5, (int) $this->database->table('trf_spaces')->where('id', self::SPACE)->value('policy_epoch'));
    }

    private function seedFeature(string $key, FeatureKind $kind): string
    {
        $id = (string) Str::uuid();
        $this->database->table('trf_features')->insert([
            'space_id' => self::SPACE,
            'id' => $id,
            'feature_key' => $key,
            'definition_version' => 1,
            'kind' => $kind->value,
            'requires_context' => false,
            'handler_id' => BuiltinFeatureEvaluator::ID,
            'handler_version' => BuiltinFeatureEvaluator::VERSION,
            'config_schema_ref' => json_encode(['id' => $key], JSON_THROW_ON_ERROR),
            'config_schema_version' => '1',
        ]);

        return $id;
    }

    /**
     * @param  array<string, array{featureId: string, ruleState: RuleState, limitMinor?: ?string}>  $terms
     */
    private function draft(int $version, string $id, ?string $baseVersionId, array $terms): string
    {
        $rows = [];
        foreach ($terms as $featureKey => $term) {
            $rows[] = [
                'space_id' => self::SPACE,
                'id' => (string) Str::uuid(),
                'version_id' => $id,
                'feature_id' => $term['featureId'],
                'feature_key' => $featureKey,
                'rule_state' => $term['ruleState']->value,
                'limit_minor' => $term['limitMinor'] ?? null,
                'meter_policy_ref' => null,
                'params_json' => null,
                'schema_version' => null,
                'override_policy' => 'forbidden',
                'origin_version_id' => $id,
            ];
        }
        $this->database->table('trf_plan_versions')->insert([
            'space_id' => self::SPACE,
            'id' => $id,
            'plan_id' => $this->plan,
            'version' => $version,
            'base_version_id' => $baseVersionId,
        ]);
        $this->store->insertTerms($this->database, $rows);

        return $id;
    }

    private function publish(string $versionId, string $operationKey, int $expectedRevision): CatalogResult
    {
        $publisher = $this->app->make(PublishPlanVersion::class);
        $input = $publisher->input(self::SPACE, $versionId);

        return $publisher->publish(self::SPACE, $versionId, $expectedRevision, $operationKey, $this->proof($versionId, $operationKey, $expectedRevision, $input));
    }

    /** @param array<string, mixed> $input */
    private function proof(string $versionId, string $operationKey, int $expectedRevision, array $input): AdminProof
    {
        $digest = AdminProof::digest(
            $this->actor, $this->source, self::SPACE, PublishPlanVersion::ACTION, $versionId, $operationKey, $expectedRevision, $input,
        );

        return new AdminProof($this->actor, $this->source, self::SPACE, PublishPlanVersion::ACTION, $versionId, $operationKey, $digest, new DateTimeImmutable('+5 minutes'));
    }
}
