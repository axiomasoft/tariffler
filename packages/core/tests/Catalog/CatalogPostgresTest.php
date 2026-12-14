<?php

declare(strict_types=1);

namespace Tariffler\Tests\Catalog;

use DateTimeImmutable;
use Illuminate\Database\Migrations\Migrator;
use Illuminate\Database\PostgresConnection;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Orchestra\Testbench\Attributes\DefineEnvironment;
use Orchestra\Testbench\TestCase;
use Packman\Plugins\Contracts\Contributions\Extensions;
use Packman\Plugins\Exceptions\Graph\MissingExtensionException;
use Packman\Plugins\Laravel\PluginsServiceProvider;
use PDO;
use PHPUnit\Framework\Attributes\TestWith;
use Ramsey\Uuid\Uuid;
use Symfony\Component\Process\InputStream;
use Symfony\Component\Process\Process;
use Tariffler\Core\Catalog\AssignPlan;
use Tariffler\Core\Catalog\BuiltinFeatureEvaluator;
use Tariffler\Core\Catalog\PublishPlanVersion;
use Tariffler\Core\Catalog\RetirePlanVersion;
use Tariffler\Core\Catalog\SetOverride;
use Tariffler\Core\Contracts\FeatureEvaluator;
use Tariffler\Core\Data\AdminProof;
use Tariffler\Core\Data\CanonicalJson;
use Tariffler\Core\Data\CatalogResult;
use Tariffler\Core\Data\Ref;
use Tariffler\Core\Database\CentralConnection;
use Tariffler\Core\Enums\FeatureKind;
use Tariffler\Core\Enums\OverrideAction;
use Tariffler\Core\Enums\OverridePolicy;
use Tariffler\Core\Enums\RuleState;
use Tariffler\Core\Storage\CatalogStore;
use Tariffler\Core\TarifflerServiceProvider;

final class CatalogPostgresTest extends TestCase
{
    private const string PREFIX = 'app_';

    private const string SPACE = 'e1200000-0000-4000-8000-000000000001';

    private const string OTHER_SPACE = 'e1200000-0000-4000-8000-000000000002';

    private const string V1 = 'e1200000-0000-4000-8000-000000000011';

    private const string V2 = 'e1200000-0000-4000-8000-000000000012';

    private CatalogStore $store;

    private PostgresConnection $database;

    private PostgresConnection $migrationDatabase;

    private string $schema;

    private Ref $actor;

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
        $this->database->setTablePrefix(self::PREFIX);
        $this->app->make(Migrator::class)->path(dirname(__DIR__, 2).'/database/migrations');
        $migrationDatabase = $this->app->make(Migrator::class)->resolveConnection($this->database->getName());
        self::assertInstanceOf(PostgresConnection::class, $migrationDatabase);
        $this->migrationDatabase = $migrationDatabase;
        $this->migrationDatabase->setTablePrefix(self::PREFIX);
        $this->migrationDatabase->transaction(function (): void {
            // The extension lives across fixture schemas. Serialize installation on a fresh database.
            $this->migrationDatabase->select('SELECT pg_advisory_xact_lock(hashtext(?))', ['tariffler.catalog.btree_gist']);
            $this->migrationDatabase->statement('CREATE EXTENSION IF NOT EXISTS btree_gist WITH SCHEMA public');
        });
        $this->schema = $this->createSchema();
        $this->migrateCatalog($this->schema);
        $this->actor = new Ref('commerce', 'operator', 'catalog-admin');
        $this->subject = new Ref('acme', 'school', 'school-A');
        $this->evidence = new Ref('commerce', 'evidence', 'approval');
        $this->seedSpace(self::SPACE);
        $this->seedSpace(self::OTHER_SPACE);
        $this->plan = $this->seedPlan(self::SPACE);
    }

    protected function tearDown(): void
    {
        try {
            if (isset($this->schema)) {
                $this->dropSchema($this->schema);
            }
        } finally {
            parent::tearDown();
        }
    }

    protected function configureDirectMigrationConnection($app): void
    {
        $connection = 'database.connections.'.CentralConnection::name();
        $config = $app['config'];
        if (! $config->get($connection.'.direct')) {
            $config->set($connection.'.direct', ['host' => $config->get($connection.'.host')]);
        }
    }

    #[DefineEnvironment('configureDirectMigrationConnection')]
    public function test_fixture_migrations_and_cleanup_preserve_a_preexisting_catalog(): void
    {
        self::assertNotSame($this->database->scalar('SELECT pg_backend_pid()'), $this->migrationDatabase->scalar('SELECT pg_backend_pid()'));
        $version = $this->draft(1, self::V1);
        $isolated = $this->createSchema();
        try {
            $this->migrateCatalog($isolated);
            self::assertSame($isolated, $this->database->scalar('SELECT current_schema()'));
            self::assertSame($isolated, $this->migrationDatabase->scalar('SELECT current_schema()'));
            self::assertTrue($this->database->scalar('SELECT to_regclass(?) IS NOT NULL', [self::PREFIX.'migrations']));
            self::assertTrue($this->database->scalar('SELECT to_regclass(?) IS NOT NULL', [self::PREFIX.'trf_plan_versions']));
            self::assertSame(0, $this->database->table('trf_plan_versions')->count());
            self::assertSame(0, Artisan::call('migrate:rollback', [
                '--database' => $this->database->getName(),
                '--force' => true,
            ]), Artisan::output());
            self::assertFalse($this->database->scalar('SELECT to_regclass(?) IS NOT NULL', [self::PREFIX.'trf_plan_versions']));
            self::assertFalse($this->database->scalar('SELECT to_regprocedure(?) IS NOT NULL', [self::PREFIX.'trf_guard_plan_term()']));
            self::assertFalse($this->database->scalar('SELECT to_regprocedure(?) IS NOT NULL', [self::PREFIX.'trf_ref_key(jsonb)']));
        } finally {
            $this->dropSchema($isolated);
            $this->useCatalogSchema($this->schema);
        }

        self::assertSame($version, $this->versionRow($version)->id);
    }

    public function test_dropping_one_catalog_schema_preserves_exclusions_in_another(): void
    {
        $otherSchema = $this->createSchema();
        try {
            $this->migrateCatalog($otherSchema);
            $this->dropSchema($this->schema);
            $this->schema = $otherSchema;
        } finally {
            if ($this->schema !== $otherSchema) {
                $this->dropSchema($otherSchema);
            }
        }

        foreach (['trf_assignment_revisions', 'trf_overrides'] as $table) {
            self::assertSame(1, $this->database->scalar(
                "SELECT count(*) FROM pg_constraint WHERE contype = 'x' AND conrelid = to_regclass(?)",
                [self::PREFIX.$table],
            ), $table);
        }
    }

    public function test_publication_materializes_exact_states_and_retire_preserves_pinned_assignments(): void
    {
        $journal = $this->seedFeature('journal');
        $denied = $this->seedFeature('blocked');
        $meter = $this->seedFeature('tokens', FeatureKind::Metered);
        $unlimited = $this->seedFeature('storage', FeatureKind::Metered);
        $this->seedFeature('absent');
        $v1 = $this->draft(1, self::V1, terms: [
            'journal' => ['featureId' => $journal, 'ruleState' => RuleState::Enabled],
            'blocked' => ['featureId' => $denied, 'ruleState' => RuleState::Denied],
            'tokens' => ['featureId' => $meter, 'ruleState' => RuleState::Limited, 'limitMinor' => '0'],
            'storage' => ['featureId' => $unlimited, 'ruleState' => RuleState::Unlimited],
        ]);
        self::assertSame([], $this->store->terms(self::SPACE, $v1));
        $revision = $this->versionRow($v1)->draft_revision;
        self::assertSame('invalid_admin_proof', $this->app->make(PublishPlanVersion::class)->publish(
            self::SPACE, $v1, $revision, 'v1', $this->proof(
                PublishPlanVersion::ACTION, self::V2, 'v1', $revision,
                input: $this->app->make(PublishPlanVersion::class)->input(self::SPACE, $v1),
            ),
        )->rejection);
        self::assertSame(0, $this->spaceEpoch());
        self::assertSame(1, $this->publish($v1, 'v1')->policyEpoch);

        $assignment = $this->assign('school-A', $v1, '2026-04-01', '2026-05-01', 0, 'contract-1');
        self::assertNotNull($assignment->resultRef);
        $v2 = $this->draft(2, self::V2, $v1, [
            'journal' => ['featureId' => $journal, 'ruleState' => RuleState::Denied],
        ]);
        self::assertSame(3, $this->publish($v2, 'v2')->policyEpoch);
        $terms = $this->store->terms(self::SPACE, $v2);
        self::assertArrayNotHasKey('absent', $terms);
        self::assertSame(RuleState::Denied, $terms['blocked']->ruleState);
        self::assertSame(RuleState::Limited, $terms['tokens']->ruleState);
        self::assertSame('0', $terms['tokens']->limitMinor);
        self::assertSame(RuleState::Unlimited, $terms['storage']->ruleState);
        self::assertNull($terms['storage']->limitMinor);
        self::assertSame($v1, $terms['tokens']->originVersionId);
        self::assertSame($v2, $terms['journal']->originVersionId);
        self::assertSame(RuleState::Enabled, $this->store->terms(self::SPACE, $v1)['journal']->ruleState);
        self::assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $this->versionRow($v2)->terms_digest);
        $v3 = $this->store->createDraft(self::SPACE, $this->plan, 3, $v2);
        self::assertSame(4, $this->publish($v3, 'v3')->policyEpoch);
        self::assertSame($v1, $this->store->terms(self::SPACE, $v3)['tokens']->originVersionId);
        self::assertSame($this->versionRow($v2)->terms_digest, $this->versionRow($v3)->terms_digest);

        $revision = $this->versionRow($v1)->draft_revision;
        $retired = $this->app->make(RetirePlanVersion::class)->retire(
            self::SPACE, $v1, $revision, 'retire-v1', $this->proof(RetirePlanVersion::ACTION, $v1, 'retire-v1', $revision),
        );
        self::assertSame(5, $retired->policyEpoch);
        $existing = $this->assignmentsAt('2026-04-15', 5)[0];
        self::assertSame($v1, $existing->plan_version_id);
        self::assertSame($assignment->resultRef, $existing->assignment_id);
        self::assertSame('version_unavailable', $this->assign('school-B', $v1, '2026-04-01', null, 0, 'new-v1')->rejection);
        self::assertSame(5, $this->spaceEpoch());

        $schema = $this->database->scalar('SELECT current_schema()');
        $this->assertSqlState('55000', fn () => $this->database->transaction(function () use ($schema, $v1): void {
            $this->database->statement('SET LOCAL search_path TO pg_catalog');
            $this->database->table($schema.'.trf_plan_terms')->where('version_id', $v1)
                ->where('feature_key', 'journal')->update(['rule_state' => 'denied']);
        }));
        $this->assertSqlState('55000', fn () => $this->database->table('trf_plan_terms')->where('version_id', $v2)->delete());
        $this->assertSqlState('55000', fn () => $this->database->table('trf_plan_terms')
            ->insert($this->rawTerm($v2, $journal, 'another')));
        $termTable = $this->database->getQueryGrammar()->wrapTable('trf_plan_terms');
        $this->assertSqlState('55000', fn () => $this->database->statement("TRUNCATE $termTable"));
        $this->assertSqlState('55000', fn () => $this->database->table('trf_plan_versions')->where('id', $v1)->delete());
        $this->assertSqlState('55000', fn () => $this->database->table('trf_plan_versions')->where('id', $v1)
            ->update(['retired_at' => '2026-12-01']));
        $this->assertSqlState('55000', fn () => $this->database->table('trf_features')->where('id', $journal)
            ->update(['handler_version' => '2']));
    }

    public function test_draft_and_publication_accept_more_terms_than_fit_in_one_postgres_insert(): void
    {
        // Twelve bound values per term exceed PostgreSQL's limit of 65,535 parameters.
        $termCount = 5462;
        $terms = [];
        for ($i = 0; $i < $termCount; $i++) {
            $key = 'feature-'.$i;
            $terms[$key] = ['featureId' => $this->seedFeature($key), 'ruleState' => RuleState::Enabled];
        }

        $base = $this->draft(1, self::V1, terms: $terms);
        $storedTerms = $this->database->table('trf_plan_terms')->where('space_id', self::SPACE);
        self::assertSame($termCount, (clone $storedTerms)->where('version_id', $base)->count());
        self::assertSame(1, $this->publish($base, 'publish-large-base')->policyEpoch);

        $child = $this->draft(2, self::V2, $base);
        self::assertSame(2, $this->publish($child, 'publish-large-child')->policyEpoch);
        self::assertSame($termCount, (clone $storedTerms)->where('version_id', $child)->count());
        self::assertSame($termCount, $storedTerms->where('version_id', $child)->where('origin_version_id', $base)->count());
        self::assertSame($this->versionRow($base)->terms_digest, $this->versionRow($child)->terms_digest);
    }

    public function test_publication_accepts_an_uppercase_version_uuid_with_own_terms(): void
    {
        $journal = $this->seedFeature('journal');
        $draft = $this->draft(1, self::V1, terms: [
            'journal' => ['featureId' => $journal, 'ruleState' => RuleState::Enabled],
        ]);

        $result = $this->publish(strtoupper($draft), 'publish-uppercase');

        self::assertSame(1, $result->policyEpoch, $result->rejection ?? '');
        self::assertSame($draft, $result->resultRef);
        self::assertSame($draft, $this->store->terms(self::SPACE, $draft)['journal']->originVersionId);
    }

    public function test_repeatable_read_editor_cannot_change_feature_after_first_publication(): void
    {
        $feature = $this->seedFeature('journal');
        $editor = $this->app['db']->build(array_replace($this->database->getConfig(), [
            'name' => 'tariffler_feature_editor',
            'prefix' => self::PREFIX,
            'search_path' => $this->schema,
        ]));
        self::assertInstanceOf(PostgresConnection::class, $editor);
        $editor->beginTransaction();
        try {
            $editor->statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
            self::assertNotSame($this->database->scalar('SELECT pg_backend_pid()'), $editor->scalar('SELECT pg_backend_pid()'));
            $definition = $editor->table('trf_features')->where('space_id', self::SPACE)->where('id', $feature);
            self::assertSame(BuiltinFeatureEvaluator::VERSION, (clone $definition)->value('handler_version'));
            self::assertFalse($editor->table('trf_plan_terms')->where('feature_id', $feature)->exists());

            $draft = $this->draft(1, self::V1, terms: [
                'journal' => ['featureId' => $feature, 'ruleState' => RuleState::Enabled],
            ]);
            self::assertSame(1, $this->publish($draft, 'publish')->policyEpoch);
            $digest = $this->versionRow($draft)->terms_digest;

            $this->assertSqlState('40001', fn () => $definition->update(['handler_version' => '2']));
        } finally {
            $editor->rollBack();
            $editor->disconnect();
        }

        self::assertSame(BuiltinFeatureEvaluator::VERSION, $this->store->terms(self::SPACE, $draft)['journal']->handlerVersion);
        self::assertSame($digest, $this->versionRow($draft)->terms_digest);
        self::assertSame(1, $this->spaceEpoch());
    }

    public function test_sql_term_edits_invalidate_approval_of_the_previous_draft_revision(): void
    {
        $journal = $this->seedFeature('journal');
        $extra = $this->seedFeature('extra');
        $draft = $this->draft(1, self::V1, terms: [
            'journal' => ['featureId' => $journal, 'ruleState' => RuleState::Enabled],
        ]);
        $revision = $this->versionRow($draft)->draft_revision;
        $proof = $this->proof(PublishPlanVersion::ACTION, $draft, 'publish', $revision);

        $terms = $this->database->table('trf_plan_terms')->where('version_id', $draft);
        (clone $terms)->where('feature_key', 'journal')->update(['rule_state' => RuleState::Denied->value]);
        self::assertSame($revision + 1, $this->versionRow($draft)->draft_revision);
        $publisher = $this->app->make(PublishPlanVersion::class);
        self::assertSame('stale_revision', $publisher->publish(self::SPACE, $draft, $revision, 'publish', $proof)->rejection);
        self::assertSame('draft', $this->versionRow($draft)->state);
        self::assertSame(0, $this->spaceEpoch());
        self::assertSame('rejected', $this->database->table('trf_commands')->whereNull('policy_epoch')->sole()->result_code);

        $this->database->table('trf_plan_terms')->insert($this->rawTerm($draft, $extra, 'extra'));
        self::assertSame($revision + 2, $this->versionRow($draft)->draft_revision);
        (clone $terms)->where('feature_key', 'extra')->delete();
        self::assertSame($revision + 3, $this->versionRow($draft)->draft_revision);
        self::assertSame('idempotency_conflict', $this->publish($draft, 'publish')->rejection);
        self::assertSame(1, $this->publish($draft, 'publish-revised')->policyEpoch);
        self::assertSame(RuleState::Denied, $this->store->terms(self::SPACE, $draft)['journal']->ruleState);
    }

    public function test_sql_base_change_invalidates_approval_of_the_previous_draft_revision(): void
    {
        $journal = $this->seedFeature('journal');
        $first = $this->draft(1, self::V1, terms: [
            'journal' => ['featureId' => $journal, 'ruleState' => RuleState::Enabled],
        ]);
        $second = $this->draft(2, self::V2, terms: [
            'journal' => ['featureId' => $journal, 'ruleState' => RuleState::Denied],
        ]);
        self::assertSame(1, $this->publish($first, 'first-base')->policyEpoch);
        self::assertSame(2, $this->publish($second, 'second-base')->policyEpoch);

        $draft = $this->store->createDraft(self::SPACE, $this->plan, 3, $first);
        $revision = $this->versionRow($draft)->draft_revision;
        $proof = $this->proof(PublishPlanVersion::ACTION, $draft, 'publish-draft', $revision);
        $draftRow = $this->database->table('trf_plan_versions')->where('id', $draft);
        $draftRow->update(['base_version_id' => $first]);
        self::assertSame($revision, $this->versionRow($draft)->draft_revision);

        $draftRow->update(['base_version_id' => $second, 'draft_revision' => $revision]);
        $publisher = $this->app->make(PublishPlanVersion::class);
        self::assertSame('stale_revision', $publisher->publish(self::SPACE, $draft, $revision, 'publish-draft', $proof)->rejection);
        self::assertSame($revision + 1, $this->versionRow($draft)->draft_revision);
        $this->assertSqlState('55000', fn () => $draftRow->update(['draft_revision' => $revision]));
        self::assertSame('draft', $this->versionRow($draft)->state);
        self::assertSame([], $this->store->termRows($this->database, self::SPACE, $draft));
        self::assertSame(2, $this->spaceEpoch());
        self::assertSame(3, $this->database->table('trf_commands')->count());

        self::assertSame(3, $this->publish($draft, 'publish-revised-draft')->policyEpoch);
        $term = $this->store->terms(self::SPACE, $draft)['journal'];
        self::assertSame(RuleState::Denied, $term->ruleState);
        self::assertSame($second, $term->originVersionId);
    }

    public function test_reimporting_a_draft_with_the_same_uuid_and_revision_invalidates_approval(): void
    {
        $feature = $this->seedFeature('journal');
        $term = ['featureId' => $feature, 'ruleState' => RuleState::Enabled];
        $draft = $this->draft(1, self::V1, terms: ['journal' => $term]);
        $publisher = $this->app->make(PublishPlanVersion::class);
        $revision = $this->versionRow($draft)->draft_revision;
        $oldInput = $publisher->input(self::SPACE, $draft);
        $proof = $this->proof(PublishPlanVersion::ACTION, $draft, 'publish', $revision, input: $oldInput);

        $row = $this->database->table('trf_plan_versions')->where('id', $draft);
        $this->database->table('trf_plan_terms')->where('version_id', $draft)->delete();
        (clone $row)->delete();
        $this->database->table('trf_plan_versions')->insert([
            'space_id' => self::SPACE, 'id' => $draft, 'plan_id' => $this->plan, 'version' => 1, ...$oldInput,
        ]);
        $this->database->table('trf_plan_terms')->insert([
            ...$this->rawTerm($draft, $feature, 'journal'), 'rule_state' => RuleState::Denied->value,
        ]);
        self::assertSame($revision, $this->versionRow($draft)->draft_revision);
        $this->assertSqlState('55000', fn () => (clone $row)->update($oldInput));
        self::assertSame('invalid_admin_proof', $publisher->publish(self::SPACE, $draft, $revision, 'publish', $proof)->rejection);
        self::assertSame('draft', $this->versionRow($draft)->state);
        self::assertSame(0, $this->spaceEpoch());
        self::assertSame(0, $this->database->table('trf_commands')->count());

        self::assertSame(1, $this->publish($draft, 'publish')->policyEpoch);
        self::assertSame(RuleState::Denied, $this->store->terms(self::SPACE, $draft)['journal']->ruleState);
    }

    public function test_assignment_rejects_unapproved_input_before_advancing_policy(): void
    {
        $v1 = $this->draft(1, self::V1);
        $v2 = $this->draft(2, self::V2);
        self::assertSame(1, $this->publish($v1, 'v1')->policyEpoch);
        self::assertSame(2, $this->publish($v2, 'v2')->policyEpoch);

        $from = new DateTimeImmutable('2026-04-01Z');
        $until = new DateTimeImmutable('2026-05-01Z');
        $otherSubject = new Ref('acme', 'school', 'school-B');
        $key = 'school-assignment';
        $operation = 'contract';
        $proof = $this->proof(
            AssignPlan::ACTION, $key, $operation, 0,
            input: AssignPlan::input($v1, $this->subject, $from, $until, $this->evidence),
        );
        $assigner = $this->app->make(AssignPlan::class);

        foreach ([
            [$v2, $otherSubject, $until, 0],
            [$v2, $this->subject, $until, 0],
            [$v1, $otherSubject, $until, 0],
            [$v1, $this->subject, null, 0],
            [$v1, $this->subject, $until, 1],
        ] as [$version, $subject, $end, $revision]) {
            self::assertSame('invalid_admin_proof', $assigner->assign(
                self::SPACE, $key, $version, $subject, $from, $end, $revision, $operation, $proof, $this->evidence,
            )->rejection);
        }
        self::assertSame(2, $this->spaceEpoch());
        self::assertSame(2, $this->database->table('trf_commands')->count());
        self::assertSame(0, $this->database->table('trf_assignments')->count());
        self::assertSame(0, $this->database->table('trf_assignment_revisions')->count());

        self::assertSame(3, $assigner->assign(
            self::SPACE, $key, $v1, $this->subject, $from, $until, 0, $operation, $proof, $this->evidence,
        )->policyEpoch);
        self::assertSame($v1, $this->assignmentsAt('2026-04-15', 3)[0]->plan_version_id);
        self::assertSame($proof->inputDigest, $this->database->table('trf_commands')
            ->where('command_kind', AssignPlan::ACTION)->where('operation_key', $operation)->value('input_digest'));
    }

    public function test_command_sources_have_independent_operation_keys_for_the_same_actor(): void
    {
        $key = 'publish-1';
        $operatorConsole = new Ref('commerce', 'command-source', 'operator-console');
        $importer = new Ref('commerce', 'command-source', 'importer');
        $publisher = $this->app->make(PublishPlanVersion::class);

        foreach ([$this->draft(1, self::V1), $this->draft(2, self::V2)] as $index => $draft) {
            $source = $index === 0 ? $operatorConsole : $importer;
            $proof = $this->proof(PublishPlanVersion::ACTION, $draft, $key, 1, source: $source);
            $result = $publisher->publish(self::SPACE, $draft, 1, $key, $proof);
            self::assertSame($index + 1, $result->policyEpoch);
            self::assertEquals($result, $publisher->publish(self::SPACE, $draft, 1, $key, $proof));

            $receipt = $this->database->table('trf_commands')->where('space_id', self::SPACE)
                ->where('command_kind', PublishPlanVersion::ACTION)->where('operation_key', $key)
                ->where('source_ref', $source->key())->first();
            self::assertSame($draft, $receipt?->result_ref);
            self::assertSame($proof->inputDigest, $receipt->input_digest);
            self::assertEquals(json_decode($this->actor->key()), json_decode($this->versionRow($draft)->published_by));
        }
        $this->database->table('trf_commands')->where('source_ref', $operatorConsole->key())->update([
            'source_ref' => $this->database->raw(<<<'SQL'
                source_ref || '{"display_name":"Operator console"}'::jsonb
                SQL),
        ]);
        $third = $this->store->createDraft(self::SPACE, $this->plan, 3);
        self::assertSame('idempotency_conflict', $publisher->publish(
            self::SPACE, $third, 1, $key, $this->proof(PublishPlanVersion::ACTION, $third, $key, 1, source: $operatorConsole),
        )->rejection);
        self::assertSame('draft', $this->versionRow($third)->state);
        self::assertSame(2, $this->spaceEpoch());
    }

    public function test_command_and_authority_head_keys_ignore_ref_display_metadata(): void
    {
        $source = ['namespace' => 'commerce', 'type' => 'command-source', 'external_id' => 'import'];
        $command = [
            'space_id' => self::SPACE,
            'source_ref' => json_encode($source, JSON_THROW_ON_ERROR),
            'command_kind' => 'import',
            'operation_key' => 'import-1',
            'input_digest' => 'digest',
            'result_code' => 'succeeded',
            'recorded_at' => '2026-04-01T00:00:00Z',
        ];
        $commands = $this->database->table('trf_commands');
        $commands->insert($command);
        $this->assertSqlState('23505', fn () => $commands->insert([
            ...$command, 'source_ref' => json_encode([...$source, 'display_name' => 'Importer'], JSON_THROW_ON_ERROR),
        ]));
        $this->assertSqlState('23502', fn () => $commands->insert([...$command, 'source_ref' => '{}']));

        $authority = ['namespace' => 'commerce', 'type' => 'authority', 'external_id' => 'operator'];
        $stream = ['namespace' => 'commerce', 'type' => 'stream', 'external_id' => 'school'];
        $head = [
            'space_id' => self::SPACE,
            'authority_ref' => json_encode($authority, JSON_THROW_ON_ERROR),
            'stream_scope_ref' => json_encode($stream, JSON_THROW_ON_ERROR),
            'head_kind' => 'stream',
            'scope_key' => 'all',
            'epoch' => 1,
            'observed_through' => 1,
            'stream_gap' => false,
            'blocked' => false,
            'proof_policy_version' => '1',
        ];
        $heads = $this->database->table('trf_authority_heads');
        $heads->insert($head);
        foreach (['authority_ref' => $authority, 'stream_scope_ref' => $stream] as $column => $ref) {
            $this->assertSqlState('23505', fn () => $heads->insert([
                ...$head, $column => json_encode([...$ref, 'display_name' => 'Renamed'], JSON_THROW_ON_ERROR),
            ]));
        }
        $heads->insert([...$head, 'stream_scope_ref' => json_encode([...$stream, 'external_id' => 'another'], JSON_THROW_ON_ERROR)]);
        self::assertSame(2, $heads->count());
    }

    public function test_retroactive_assignment_keeps_both_time_axes_and_the_stable_header(): void
    {
        $v1 = $this->draft(1, self::V1);
        $v2 = $this->draft(2, self::V2);
        self::assertSame(1, $this->publish($v1, 'v1')->policyEpoch);
        self::assertSame(2, $this->publish($v2, 'v2')->policyEpoch);
        $before = $this->assign('school-A', $v1, '2026-04-01', '2026-05-01', 0, 'contract-1');
        $initialSegments = $this->database->table('trf_assignment_revisions')->where('assignment_id', $before->resultRef);
        $this->assertSqlState('23502', fn () => $initialSegments->update([
            'subject_ref' => $this->database->raw("jsonb_set(subject_ref, '{external_id}', '42'::jsonb)"),
        ]));
        $initialSegments->update([
            'subject_ref' => $this->database->raw(<<<'SQL'
                subject_ref || '{"display_name":"School A"}'::jsonb
                SQL),
        ]);
        $after = $this->assign('school-A', $v2, '2026-04-10', '2026-04-20', 1, 'contract-2');
        self::assertSame(3, $before->policyEpoch);
        self::assertSame(4, $after->policyEpoch);
        self::assertSame($before->resultRef, $after->resultRef);
        self::assertSame(3, $this->store->epochAt(self::SPACE, $before->recordedAt));
        self::assertSame(4, $this->store->epochAt(self::SPACE, $after->recordedAt));
        self::assertSame(3, $this->store->epochAt(self::SPACE, $after->recordedAt->modify('-1 microsecond')));

        $oldRows = $this->assignmentsAt('2026-04-15', 3);
        self::assertCount(1, $oldRows);
        $old = $oldRows[0];
        self::assertSame($v1, $old->plan_version_id);
        self::assertSame('[3,4)', $old->known);
        foreach (['2026-04-09' => $v1, '2026-04-10' => $v2, '2026-04-15' => $v2, '2026-04-20' => $v1] as $date => $version) {
            $rows = $this->assignmentsAt($date, 4);
            self::assertCount(1, $rows);
            self::assertSame($version, $rows[0]->plan_version_id);
            self::assertSame($old->assignment_id, $rows[0]->assignment_id);
            self::assertSame(2, $rows[0]->revision);
            self::assertSame('[4,)', $rows[0]->known);
            self::assertNotSame($old->id, $rows[0]->id);
        }
        self::assertSame([], $this->assignmentsAt('2026-05-01', 4));
        self::assertSame('stale_revision', $this->assign('school-A', $v2, '2026-04-11', '2026-04-12', 1, 'stale')->rejection);
        self::assertSame('overlapping_segments', $this->assign('overlap', $v2, '2026-04-09', '2026-04-10', 0, 'overlap')->rejection);
        self::assertSame(1, $this->database->table('trf_assignments')->count());
        self::assertSame(4, $this->spaceEpoch());
        self::assertSame(5, $this->assign('parallel', $v1, '2026-04-09', '2026-04-11', 0, 'parallel', 'secondary')->policyEpoch);
        self::assertSame(6, $this->assign('next-month', $v2, '2026-05-01', null, 0, 'adjacent')->policyEpoch);
        self::assertSame($v2, $this->assignmentsAt('2026-05-01', 6)[0]->plan_version_id);
        self::assertCount(2, $this->assignmentsAt('2026-04-10', 6));
    }

    public function test_sql_requires_both_overage_refs_to_be_valid_or_absent(): void
    {
        $version = $this->draft(1, self::V1);
        self::assertSame(1, $this->publish($version, 'v1')->policyEpoch);
        $assignment = $this->assign('school-A', $version, '2026-04-01', null, 0, 'assignment');
        self::assertSame(2, $assignment->policyEpoch);
        $segment = $this->database->table('trf_assignment_revisions')->where('assignment_id', $assignment->resultRef);
        self::assertSame(1, $segment->update(['funding_mode' => 'direct']));

        $basis = (new Ref('commerce', 'basis', 'B'))->key();
        $payer = (new Ref('commerce', 'payer', 'P'))->key();
        foreach ([
            [$basis, 'null'],
            ['null', $payer],
            ['null', 'null'],
            [$basis, null],
            [null, $payer],
            [$basis, '{}'],
            [$basis, '{"namespace":"commerce","type":"payer","external_id":42}'],
            ['{"namespace":"commerce","type":"basis","external_id":""}', $payer],
        ] as [$overageBasisRef, $payerRef]) {
            $this->assertSqlState('23514', fn () => $segment->update([
                'overage_basis_ref' => $overageBasisRef,
                'payer_ref' => $payerRef,
            ]));
        }

        self::assertSame(1, $segment->update(['overage_basis_ref' => $basis, 'payer_ref' => $payer]));
    }

    public function test_local_block_uses_subject_context_and_feature_without_an_assignment(): void
    {
        $journal = $this->seedFeature('journal');
        $journalV2 = $this->seedFeature('journal', definitionVersion: 2);
        $when = new DateTimeImmutable('2026-04-15Z');
        $from = new DateTimeImmutable('2026-04-01Z');
        $proof = $this->proof(
            SetOverride::ACTION, 'school-block', 'block-1', 0,
            input: SetOverride::input($this->subject, $journal, OverrideAction::LocalBlock, $from, null, $this->actor, $this->evidence, 'lesson'),
        );
        self::assertSame('invalid_admin_proof', $this->app->make(SetOverride::class)->override(
            self::SPACE, 'school-block', $this->subject, $journal, OverrideAction::LocalBlock, $from, null,
            0, 'block-1', $proof, $this->actor, $this->evidence, 'another-context',
        )->rejection);
        $before = $this->block('school-block', $journal, '2026-04-01', null, 0, 'block-1');
        self::assertSame(1, $before->policyEpoch);
        $originalBlock = $this->database->table('trf_overrides')->where('id', $before->resultRef);
        $this->assertSqlState('23502', fn () => $originalBlock->update([
            'target_ref' => $this->database->raw("target_ref - 'external_id'"),
        ]));
        $originalBlock->update([
            'target_ref' => $this->database->raw(<<<'SQL'
                target_ref || '{"display_name":"School A"}'::jsonb
                SQL),
        ]);
        self::assertSame(0, $this->database->table('trf_assignments')->count());
        self::assertSame([], $this->store->localBlocksAt(self::SPACE, $this->subject, 'lesson', 'journal', $when, 0));
        $original = $this->store->localBlocksAt(self::SPACE, $this->subject, 'lesson', 'journal', $when, 1);
        self::assertCount(1, $original);
        self::assertNull($original[0]->assignment_id);
        self::assertSame($before->resultRef, $original[0]->id);
        self::assertSame([], $this->store->localBlocksAt(self::SPACE, $this->subject, null, 'journal', $when, 1));
        self::assertSame([], $this->store->localBlocksAt(self::SPACE, $this->subject, 'lesson', 'storage', $when, 1));
        self::assertSame([], $this->store->localBlocksAt(self::OTHER_SPACE, $this->subject, 'lesson', 'journal', $when, 1));
        self::assertSame('overlapping_segments', $this->block('duplicate', $journal, '2026-04-10', '2026-04-20', 0, 'duplicate')->rejection);

        $after = $this->block('school-block', $journalV2, '2026-04-10', '2026-04-20', 1, 'block-2');
        self::assertSame(2, $after->policyEpoch);
        self::assertSame($journal, $this->store->localBlocksAt(self::SPACE, $this->subject, 'lesson', 'journal', $when, 1)[0]->feature_id);
        self::assertSame($journalV2, $this->store->localBlocksAt(self::SPACE, $this->subject, 'lesson', 'journal', $when, 2)[0]->feature_id);
        self::assertSame($journal, $this->store->localBlocksAt(
            self::SPACE, $this->subject, 'lesson', 'journal', new DateTimeImmutable('2026-04-20Z'), 2,
        )[0]->feature_id);
    }

    public function test_revoking_a_local_block_ends_it_at_the_requested_date_without_rewriting_history(): void
    {
        $journal = $this->seedFeature('journal');
        $original = $this->block('school-block', $journal, '2026-04-01', null, 0, 'block');
        $cutoff = new DateTimeImmutable('2026-04-20Z');
        $reason = 'Local restriction lifted';
        $proof = $this->proof(
            SetOverride::REVOKE_ACTION, 'school-block', 'lift', 1,
            input: SetOverride::revocationInput($cutoff, null, $reason, $this->evidence),
        );
        $overrides = $this->app->make(SetOverride::class);
        self::assertSame('invalid_admin_proof', $overrides->revoke(
            self::SPACE, 'school-block', $cutoff, null, 1, 'lift', $proof, 'Other reason', $this->evidence,
        )->rejection);
        $result = $overrides->revoke(self::SPACE, 'school-block', $cutoff, null, 1, 'lift', $proof, $reason, $this->evidence);
        self::assertSame(2, $result->policyEpoch, $result->rejection ?? '');
        self::assertSame('school-block', $result->resultRef);

        $blockAt = fn (DateTimeImmutable $at, int $epoch): array => $this->store->localBlocksAt(
            self::SPACE, $this->subject, 'lesson', 'journal', $at, $epoch,
        );
        $past = $blockAt($cutoff, 1);
        self::assertSame($original->resultRef, $past[0]->id);
        self::assertSame('[1,2)', $past[0]->known);
        self::assertSame([], $blockAt($cutoff, 2));
        self::assertSame(2, $blockAt(new DateTimeImmutable('2026-04-19Z'), 2)[0]->revision);
        self::assertSame(0, $this->database->table('trf_assignments')->count());

        $command = $this->database->table('trf_commands')->where('command_kind', SetOverride::REVOKE_ACTION)->first();
        $audit = json_decode($command->result_body, true, flags: JSON_THROW_ON_ERROR);
        self::assertSame($proof->inputDigest, $command->input_digest);
        self::assertEquals(json_decode($this->actor->key(), true), $audit['actor_ref']);
        self::assertEquals(json_decode($this->evidence->key(), true), $audit['evidence_ref']);
        self::assertSame($reason, $audit['reason']);
        self::assertSame(2, $audit['revision']);
        self::assertSame([$original->resultRef], $audit['replaced_segment_ids']);
        self::assertSame(3, $this->block('another-block', $journal, '2026-04-20', null, 0, 'block-after-lift')->policyEpoch);
    }

    public function test_revoking_assignment_segments_preserves_the_stable_id_and_advances_an_empty_revision(): void
    {
        $version = $this->draft(1, self::V1);
        self::assertSame(1, $this->publish($version, 'publish')->policyEpoch);
        $original = $this->assign('school-A', $version, '2026-04-01', null, 0, 'assign');
        self::assertSame(2, $original->policyEpoch);
        $assigner = $this->app->make(AssignPlan::class);
        $revoke = function (string $from, ?string $until, int $revision, string $operation) use ($assigner): CatalogResult {
            $start = new DateTimeImmutable($from.'Z');
            $end = $until === null ? null : new DateTimeImmutable($until.'Z');
            $reason = 'Contract period cancelled';
            $proof = $this->proof(
                AssignPlan::REVOKE_ACTION, 'school-A', $operation, $revision,
                input: AssignPlan::revocationInput($start, $end, $reason, $this->evidence),
            );

            return $assigner->revoke(self::SPACE, 'school-A', $start, $end, $revision, $operation, $proof, $reason, $this->evidence);
        };

        $gap = $revoke('2026-04-10', '2026-04-20', 1, 'create-gap');
        self::assertSame(3, $gap->policyEpoch, $gap->rejection ?? '');
        self::assertSame($original->resultRef, $gap->resultRef);
        self::assertSame($original->resultRef, $this->assignmentsAt('2026-04-15', 2)[0]->assignment_id);
        self::assertSame([], $this->assignmentsAt('2026-04-10', 3));
        foreach (['2026-04-09', '2026-04-20'] as $date) {
            self::assertSame($original->resultRef, $this->assignmentsAt($date, 3)[0]->assignment_id);
        }

        self::assertSame('segments_unavailable', $revoke('2026-04-10', '2026-04-20', 2, 'already-empty')->rejection);
        self::assertSame(3, $this->spaceEpoch());
        self::assertSame(4, $revoke('2026-04-01', null, 2, 'end')->policyEpoch);
        foreach (['2026-04-09', '2026-04-20'] as $date) {
            self::assertSame($original->resultRef, $this->assignmentsAt($date, 3)[0]->assignment_id);
            self::assertSame([], $this->assignmentsAt($date, 4));
        }
        self::assertSame('stale_revision', $this->assign('school-A', $version, '2026-04-01', null, 2, 'stale')->rejection);
        $reinstated = $this->assign('school-A', $version, '2026-04-01', null, 3, 'reinstate');
        self::assertSame(5, $reinstated->policyEpoch);
        self::assertSame($original->resultRef, $reinstated->resultRef);
        self::assertSame(4, $this->assignmentsAt('2026-04-09', 5)[0]->revision);
    }

    public function test_handler_and_schema_failures_roll_back_epochs_and_leave_only_draft_input(): void
    {
        $journal = $this->seedFeature('journal');
        $unknown = $this->seedFeature('unknown', handler: 'missing.evaluator');
        $base = $this->draft(1, self::V1, terms: ['journal' => ['featureId' => $journal, 'ruleState' => RuleState::Enabled]]);
        self::assertSame(1, $this->publish($base, 'base')->policyEpoch);
        $draft = $this->draft(2, self::V2, $base, [
            'unknown' => ['featureId' => $unknown, 'ruleState' => RuleState::Enabled],
        ]);
        try {
            $this->publish($draft, 'bad-handler');
            self::fail('Unknown handler was accepted.');
        } catch (MissingExtensionException) {
            self::assertSame('draft', $this->versionRow($draft)->state);
            self::assertSame(['unknown'], $this->database->table('trf_plan_terms')->where('version_id', $draft)->pluck('feature_key')->all());
            self::assertSame(1, $this->spaceEpoch());
            self::assertSame(1, $this->database->table('trf_commands')->count());
        }

        $wrongSchema = $this->store->createDraft(self::SPACE, $this->plan, 3, $base, [
            'journal' => ['featureId' => $journal, 'ruleState' => RuleState::Enabled, 'params' => [], 'schemaVersion' => '2'],
        ]);
        $wrongParams = $this->store->createDraft(self::SPACE, $this->plan, 4, $base, [
            'journal' => ['featureId' => $journal, 'ruleState' => RuleState::Enabled, 'params' => ['unknown' => true], 'schemaVersion' => '1'],
        ]);
        $wrongKind = $this->store->createDraft(self::SPACE, $this->plan, 5, $base, [
            'journal' => ['featureId' => $journal, 'ruleState' => RuleState::Limited, 'limitMinor' => '0'],
        ]);
        foreach ([$wrongSchema, $wrongParams, $wrongKind] as $version) {
            try {
                $this->publish($version, 'bad-input');
                self::fail('Invalid term was accepted.');
            } catch (InvalidArgumentException) {
                self::assertSame('draft', $this->versionRow($version)->state);
                self::assertSame(1, $this->spaceEpoch());
            }
        }
    }

    public function test_draft_rejects_a_lossy_integer_before_saving_and_preserves_its_decimal_string(): void
    {
        $journal = $this->seedFeature('journal');
        $term = ['featureId' => $journal, 'ruleState' => RuleState::Enabled, 'schemaVersion' => '1'];

        try {
            $this->draft(1, self::V1, terms: [
                'journal' => [...$term, 'params' => ['number' => 9007199254740993]],
            ]);
            self::fail('A lossy integer was stored.');
        } catch (InvalidArgumentException $exception) {
            self::assertStringContainsString('Use a decimal string.', $exception->getMessage());
        }
        self::assertSame(0, $this->database->table('trf_plan_versions')->count());

        $draft = $this->draft(1, self::V1, terms: [
            'journal' => [...$term, 'params' => ['number' => '9007199254740993']],
        ]);
        [$row] = $this->store->termRows($this->database, self::SPACE, $draft);
        self::assertSame(['number' => '9007199254740993'], $this->store->termView($row)->params);
    }

    public function test_sql_parameters_must_round_trip_without_rounding_before_publication(): void
    {
        $evaluator = $this->createStub(FeatureEvaluator::class);
        $evaluator->method('id')->willReturn('test.numeric');
        $evaluator->method('version')->willReturn('1');
        $extensions = $this->createStub(Extensions::class);
        $extensions->method('handler')->willReturn($evaluator);
        $this->app->instance(Extensions::class, $extensions);

        $feature = $this->seedFeature('numeric', handler: 'test.numeric');
        $draft = $this->draft(1, self::V1);
        $term = [...$this->rawTerm($draft, $feature, 'numeric'), 'schema_version' => '1'];
        $this->database->table('trf_plan_terms')->insert([
            ...$term, 'params_json' => '{"values":[100000000000000000001]}',
        ]);
        try {
            $this->publish($draft, 'publish-numeric');
            self::fail('Lossy SQL parameters were published.');
        } catch (InvalidArgumentException $exception) {
            self::assertStringContainsString('Use a decimal string.', $exception->getMessage());
        }
        self::assertSame('draft', $this->versionRow($draft)->state);
        self::assertNull($this->versionRow($draft)->terms_digest);
        self::assertSame(0, $this->spaceEpoch());
        self::assertSame(0, $this->database->table('trf_commands')->count());

        $this->database->table('trf_plan_terms')->where('id', $term['id'])->update([
            'params_json' => '{"values":[100000000000000000000,0.125,"100000000000000000001"]}',
        ]);
        self::assertSame(1, $this->publish($draft, 'publish-numeric')->policyEpoch);
        $child = $this->draft(2, self::V2, $draft);
        self::assertSame(2, $this->publish($child, 'inherit-numeric')->policyEpoch);
        [$source] = $this->store->termRows($this->database, self::SPACE, $draft);
        [$inherited] = $this->store->termRows($this->database, self::SPACE, $child);
        self::assertSame($source->params_json, $inherited->params_json);
        self::assertSame(['values' => [1e20, 0.125, '100000000000000000001']], $this->store->termView($inherited)->params);
        self::assertSame($draft, $inherited->origin_version_id);
        self::assertSame($this->versionRow($draft)->terms_digest, $this->versionRow($child)->terms_digest);
    }

    #[TestWith([false], 'SQL import')]
    #[TestWith([true], 'createDraft')]
    public function test_inherited_parameters_keep_the_float_type_validated_by_the_evaluator(bool $useDraftApi): void
    {
        $evaluator = $this->createMock(FeatureEvaluator::class);
        $evaluator->method('id')->willReturn('test.float');
        $evaluator->method('version')->willReturn('1');
        $evaluator->expects(self::exactly(3))->method('validate')->willReturnCallback(static function (array $params): void {
            self::assertSame(1.0, $params['rate']);
            self::assertSame([1, 1.0, 1.23456789], $params['nested']->values);
        });
        $extensions = $this->createStub(Extensions::class);
        $extensions->method('handler')->willReturn($evaluator);
        $this->app->instance(Extensions::class, $extensions);

        $feature = $this->seedFeature('rate', handler: 'test.float');
        if ($useDraftApi) {
            $base = $this->draft(1, self::V1, terms: [
                'rate' => [
                    'featureId' => $feature,
                    'ruleState' => RuleState::Enabled,
                    'schemaVersion' => '1',
                    'params' => ['rate' => 1.0, 'nested' => ['values' => [1, 1.0, 1.23456789]]],
                ],
            ]);
        } else {
            $base = $this->draft(1, self::V1);
            $this->database->table('trf_plan_terms')->insert([
                ...$this->rawTerm($base, $feature, 'rate'),
                'schema_version' => '1',
                'params_json' => '{"rate":1.0,"nested":{"values":[1,1.0,1.23456789]}}',
            ]);
        }
        self::assertSame(1, $this->publish($base, 'publish-rate')->policyEpoch);
        $digest = $this->versionRow($base)->terms_digest;

        $child = $this->draft(2, self::V2, $base);
        self::assertSame(2, $this->publish($child, 'inherit-rate')->policyEpoch);
        $grandchild = $this->store->createDraft(self::SPACE, $this->plan, 3, $child);
        self::assertSame(3, $this->publish($grandchild, 'inherit-rate-again')->policyEpoch);

        foreach ([$base, $child, $grandchild] as $versionId) {
            $term = $this->store->terms(self::SPACE, $versionId)['rate'];
            self::assertSame(1.0, $term->params['rate']);
            self::assertSame([1, 1.0, 1.23456789], $term->params['nested']->values);
            self::assertSame($base, $term->originVersionId);
            self::assertSame($digest, $this->versionRow($versionId)->terms_digest);
        }
    }

    public function test_published_parameters_and_digest_are_isolated_from_evaluators(): void
    {
        $evaluator = $this->createMock(FeatureEvaluator::class);
        $evaluator->method('id')->willReturn('test.mutating');
        $evaluator->method('version')->willReturn('1');
        $evaluator->expects(self::exactly(2))->method('validate')->willReturnCallback(static function (array $params): void {
            self::assertSame(1, $params['limits']->max);
            $params['limits']->max = 2;
        });
        $extensions = $this->createStub(Extensions::class);
        $extensions->method('handler')->willReturn($evaluator);
        $this->app->instance(Extensions::class, $extensions);

        $feature = $this->seedFeature('journal', handler: 'test.mutating');
        $draft = $this->draft(1, self::V1, terms: [
            'journal' => [
                'featureId' => $feature,
                'ruleState' => RuleState::Enabled,
                'params' => ['limits' => (object) ['max' => 1, 'options' => (object) []]],
                'schemaVersion' => '1',
            ],
        ]);
        self::assertSame(1, $this->publish($draft, 'publish-source')->policyEpoch);

        $source = $this->store->terms(self::SPACE, $draft)['journal'];
        $limits = $source->params['limits'];
        $limits->max = 2;
        $limits->options->ignored = true;

        self::assertSame('{"limits":{"max":1,"options":{}}}', CanonicalJson::encode((object) $source->params));
        $digest = CanonicalJson::digest(['digest_version' => 1, 'terms' => (object) ['journal' => [
            'definition_version' => 1,
            'kind' => 'boolean',
            'rule_state' => 'enabled',
            'limit_minor' => null,
            'override_policy' => 'forbidden',
            'origin_version_id' => $draft,
            'handler_id' => 'test.mutating',
            'handler_version' => '1',
            'schema_version' => '1',
            'params' => (object) $source->params,
            'meter_policy_ref' => null,
        ]]]);
        self::assertSame($digest, $this->versionRow($draft)->terms_digest);

        $child = $this->draft(2, self::V2, $draft);
        self::assertSame(2, $this->publish($child, 'inherit-source')->policyEpoch);
        self::assertEquals($source->params, $this->store->terms(self::SPACE, $child)['journal']->params);
        self::assertSame($digest, $this->versionRow($child)->terms_digest);
    }

    public function test_sql_rejects_mismatched_feature_keys_cross_space_links_and_draft_bases(): void
    {
        $sameSpace = $this->seedFeature('journal');
        $foreignFeature = $this->seedFeature('journal', space: self::OTHER_SPACE);
        $draft = $this->draft(1, self::V1);
        $this->assertSqlState('23503', fn () => $this->database->table('trf_plan_terms')->insert($this->rawTerm($draft, $sameSpace, 'wrong')));
        $this->assertSqlState('23503', fn () => $this->database->table('trf_plan_terms')->insert($this->rawTerm($draft, $foreignFeature, 'journal')));
        $this->assertSqlState('23503', fn () => $this->store->createDraft(self::SPACE, $this->plan, 2, $draft));
        $this->assertSqlState('23503', fn () => $this->database->table('trf_plan_versions')->where('id', $draft)
            ->update(['base_version_id' => $draft]));

        $foreign = $this->store->createDraft(self::OTHER_SPACE, $this->seedPlan(self::OTHER_SPACE), 1);
        self::assertSame(1, $this->publish($foreign, 'foreign', space: self::OTHER_SPACE)->policyEpoch);
        $this->assertSqlState('23503', fn () => $this->store->createDraft(self::SPACE, $this->plan, 2, $foreign));
        $this->assertSqlState('23503', fn () => $this->database->table('trf_plan_terms')
            ->insert(array_replace($this->rawTerm($draft, $sameSpace, 'journal'), ['origin_version_id' => $foreign])));

        self::assertSame(1, $this->publish($draft, 'local')->policyEpoch);
        self::assertSame(2, $this->assign('school-A', $draft, '2026-04-01', null, 0, 'assignment')->policyEpoch);
        $row = (array) $this->assignmentsAt('2026-04-15', 2)[0];
        unset($row['subject_key'], $row['context_key']);
        $this->assertSqlState('23503', fn () => $this->database->table('trf_assignment_revisions')->insert(array_replace($row, [
            'id' => (string) Str::uuid(), 'space_id' => self::OTHER_SPACE, 'plan_version_id' => $foreign,
        ])));
    }

    public function test_two_sessions_serialize_equal_expected_revisions_and_order_policy_time_after_the_fence(): void
    {
        $feature = $this->seedFeature('journal');
        $base = $this->draft(1, self::V1, terms: ['journal' => ['featureId' => $feature, 'ruleState' => RuleState::Enabled]]);
        self::assertSame(1, $this->publish($base, 'base')->policyEpoch);
        $contested = $this->draft(2, self::V2, $base);
        $independent = $this->store->createDraft(self::SPACE, $this->plan, 3, $base);
        $this->database->table('trf_plan_versions')->whereIn('id', [$contested, $independent])->update(['draft_revision' => 3]);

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
            $winner = $this->publish($contested, 'concurrent-winner', 3);
            self::assertSame(2, $winner->policyEpoch);
            $input->write("publish\n");
            $input->close();
            $waiting = false;
            $deadline = microtime(true) + 5;
            do {
                $worker->isRunning();
                $this->database->select('SELECT pg_stat_clear_snapshot()');
                $waiting = $this->database->scalar(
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
            self::assertSame(3, $outcome['epoch']);
            $later = new DateTimeImmutable($outcome['recorded_at']);
            self::assertLessThan($winner->recordedAt, new DateTimeImmutable($session['started_at']));
            self::assertGreaterThan($winner->recordedAt, $later);
            self::assertSame(2, $this->store->epochAt(self::SPACE, $winner->recordedAt));
            self::assertSame(3, $this->store->epochAt(self::SPACE, $later));
            self::assertSame([1, 2, 3], $this->database->table('trf_commands')->whereNotNull('policy_epoch')
                ->orderBy('recorded_at')->pluck('policy_epoch')->all());
            self::assertSame('rejected', $this->database->table('trf_commands')->where('operation_key', 'concurrent-loser')->sole()->result_code);
            self::assertSame([$feature], $this->database->table('trf_plan_terms')->where('version_id', $contested)->pluck('feature_id')->all());
        } finally {
            if ($this->database->transactionLevel() > 0) {
                $this->database->rollBack();
            }
            $worker->stop(0);
        }
    }

    public function test_nested_publication_preserves_the_outer_transaction_lock_timeout(): void
    {
        $version = $this->draft(1, self::V1);
        $revision = (int) $this->versionRow($version)->draft_revision;

        $this->database->transaction(function () use ($version, $revision): void {
            $this->database->statement("SET LOCAL lock_timeout = '10s'");

            $rejected = $this->publish($version, 'stale-publication', $revision + 1);
            self::assertSame('stale_revision', $rejected->rejection);
            self::assertSame('10s', $this->database->scalar('SHOW lock_timeout'));

            $published = $this->publish($version, 'nested-publication', $revision);
            self::assertSame(1, $published->policyEpoch, $published->rejection ?? '');
            self::assertSame('10s', $this->database->scalar('SHOW lock_timeout'));
        });
    }

    public function test_policy_time_advances_one_microsecond_if_the_clock_is_behind(): void
    {
        $this->database->table('trf_spaces')->where('id', self::SPACE)->update([
            'last_policy_recorded_at' => $this->database->raw("clock_timestamp() + interval '1 hour'"),
        ]);
        $previous = new DateTimeImmutable($this->database->table('trf_spaces')->where('id', self::SPACE)->value('last_policy_recorded_at'));
        $version = $this->draft(1, self::V1);
        $published = $this->publish($version, 'clock-skew');

        self::assertSame(1, $published->policyEpoch);
        self::assertEquals($previous->modify('+1 microsecond'), $published->recordedAt);
        self::assertSame(0, $this->store->epochAt(self::SPACE, $previous));
        self::assertSame(1, $this->store->epochAt(self::SPACE, $published->recordedAt));

        $entry = (array) $this->database->table('trf_commands')->where('space_id', self::SPACE)->first();
        unset($entry['source_key']);
        $this->assertSqlState('23505', fn () => $this->database->table('trf_commands')->insert(array_replace($entry, [
            'operation_key' => 'duplicate-epoch',
        ])));
    }

    public function test_policy_time_round_trips_under_sql_dmy_datestyle(): void
    {
        $previous = new DateTimeImmutable('2080-05-06T12:00:00.123456Z');
        $expected = $previous->modify('+1 microsecond');
        $version = $this->draft(1, self::V1);

        $this->database->transaction(function () use ($previous, $expected, $version): void {
            $this->database->statement("SET LOCAL DateStyle TO 'SQL, DMY'");
            $this->database->statement("SET LOCAL TIME ZONE 'Asia/Tokyo'");
            $this->database->table('trf_spaces')->where('id', self::SPACE)->update([
                'last_policy_recorded_at' => CatalogStore::timestamp($previous),
            ]);

            $published = $this->publish($version, 'publish-with-sql-dmy');

            self::assertSame(1, $published->policyEpoch, $published->rejection ?? '');
            self::assertEquals($expected, $published->recordedAt);
            self::assertSame('UTC', $published->recordedAt->getTimezone()->getName());
            self::assertSame(0, $this->store->epochAt(self::SPACE, $previous));
            self::assertSame(1, $this->store->epochAt(self::SPACE, $expected));
            self::assertTrue($this->database->table('trf_plan_versions')->where('id', $version)
                ->where('published_at', CatalogStore::timestamp($expected))->exists());
        });
    }

    public function test_catalog_normalizes_numeric_columns_when_pdo_stringifies_fetches(): void
    {
        $feature = $this->seedFeature('journal', definitionVersion: 2);
        $draft = $this->draft(1, self::V1, terms: [
            'journal' => ['featureId' => $feature, 'ruleState' => RuleState::Enabled],
        ]);
        $revision = $this->versionRow($draft)->draft_revision;
        $pdo = $this->database->getPdo();
        $original = $pdo->getAttribute(PDO::ATTR_STRINGIFY_FETCHES);
        $pdo->setAttribute(PDO::ATTR_STRINGIFY_FETCHES, true);
        try {
            self::assertSame((string) $revision, $this->versionRow($draft)->draft_revision);
            $published = $this->publish($draft, 'publish');
            self::assertSame(1, $published->policyEpoch, $published->rejection ?? '');
            self::assertSame(1, $this->store->epochAt(self::SPACE, $published->recordedAt));
            self::assertSame(2, $this->store->terms(self::SPACE, $draft)['journal']->definitionVersion);
            $retired = $this->app->make(RetirePlanVersion::class)->retire(
                self::SPACE, $draft, $revision, 'retire', $this->proof(RetirePlanVersion::ACTION, $draft, 'retire', $revision),
            );
            self::assertSame(2, $retired->policyEpoch, $retired->rejection ?? '');
        } finally {
            $pdo->setAttribute(PDO::ATTR_STRINGIFY_FETCHES, $original);
        }
    }

    private function createSchema(): string
    {
        $schema = 'trf_catalog_'.bin2hex(random_bytes(12));
        $this->database->statement("CREATE SCHEMA $schema");

        return $schema;
    }

    private function migrateCatalog(string $schema): void
    {
        $this->useCatalogSchema($schema);
        self::assertSame(0, Artisan::call('migrate', [
            '--database' => $this->database->getName(),
            '--force' => true,
        ]), Artisan::output());
    }

    private function useCatalogSchema(string $schema): void
    {
        $this->database->statement("SET search_path TO $schema");
        if ($this->migrationDatabase !== $this->database) {
            $this->migrationDatabase->statement("SET search_path TO $schema");
        }
    }

    private function dropSchema(string $schema): void
    {
        $this->database->statement("DROP SCHEMA $schema CASCADE");
    }

    private function draft(int $version, string $id, ?string $base = null, array $terms = []): string
    {
        Str::createUuidsUsingSequence([Uuid::fromString($id)]);
        try {
            return $this->store->createDraft(self::SPACE, $this->plan, $version, $base, $terms);
        } finally {
            Str::createUuidsNormally();
        }
    }

    private function publish(string $id, string $key, ?int $revision = null, string $space = self::SPACE): CatalogResult
    {
        $revision ??= (int) $this->versionRow($id)->draft_revision;

        return $this->app->make(PublishPlanVersion::class)->publish(
            $space, $id, $revision, $key, $this->proof(PublishPlanVersion::ACTION, $id, $key, $revision, $space),
        );
    }

    private function assign(string $key, string $version, string $from, ?string $until, int $revision, string $operation, string $slot = 'default'): CatalogResult
    {
        $validFrom = new DateTimeImmutable($from.'Z');
        $validUntil = $until === null ? null : new DateTimeImmutable($until.'Z');
        $input = AssignPlan::input($version, $this->subject, $validFrom, $validUntil, $this->evidence, slot: $slot);

        return $this->app->make(AssignPlan::class)->assign(
            self::SPACE, $key, $version, $this->subject, $validFrom, $validUntil,
            $revision, $operation, $this->proof(AssignPlan::ACTION, $key, $operation, $revision, input: $input), $this->evidence, slot: $slot,
        );
    }

    private function block(string $key, string $feature, string $from, ?string $until, int $revision, string $operation): CatalogResult
    {
        $validFrom = new DateTimeImmutable($from.'Z');
        $validUntil = $until === null ? null : new DateTimeImmutable($until.'Z');
        $input = SetOverride::input(
            $this->subject, $feature, OverrideAction::LocalBlock, $validFrom, $validUntil, $this->actor, $this->evidence, 'lesson',
        );

        return $this->app->make(SetOverride::class)->override(
            self::SPACE, $key, $this->subject, $feature, OverrideAction::LocalBlock, $validFrom, $validUntil,
            $revision, $operation, $this->proof(SetOverride::ACTION, $key, $operation, $revision, input: $input),
            $this->actor, $this->evidence, 'lesson',
        );
    }

    private function proof(
        string $action,
        string $resource,
        string $key,
        int $revision,
        string $space = self::SPACE,
        array $input = [],
        ?Ref $source = null,
    ): AdminProof {
        $source ??= new Ref('commerce', 'command-source', 'test');
        if ($action === PublishPlanVersion::ACTION && $input === []) {
            $input = $this->app->make(PublishPlanVersion::class)->input($space, $resource);
        }
        $digest = AdminProof::digest($this->actor, $source, $space, $action, $resource, $key, $revision, $input);

        return new AdminProof($this->actor, $source, $space, $action, $resource, $key, $digest, new DateTimeImmutable('+5 minutes'));
    }

    private function assignmentsAt(string $date, int $epoch): array
    {
        return $this->store->assignmentsAt(self::SPACE, $this->subject, null, new DateTimeImmutable($date.'Z'), $epoch);
    }

    private function versionRow(string $id): object
    {
        return $this->database->table('trf_plan_versions')->where('id', $id)->first();
    }

    private function spaceEpoch(): int
    {
        return $this->database->table('trf_spaces')->where('id', self::SPACE)->value('policy_epoch');
    }

    private function seedSpace(string $id): void
    {
        $this->database->table('trf_spaces')->insert([
            'id' => $id,
            'seller_namespace' => 'commerce',
            'seller_type' => 'organization',
            'seller_external_id' => 'seller',
            'environment' => 'test',
            'namespace' => 'acme',
            'space_key' => $id,
        ]);
    }

    private function seedPlan(string $space): string
    {
        $id = (string) Str::uuid();
        $this->database->table('trf_plans')->insert([
            'space_id' => $space, 'id' => $id, 'plan_key' => 'school', 'family_key' => 'education', 'title' => 'Journal',
        ]);

        return $id;
    }

    private function seedFeature(
        string $key,
        FeatureKind $kind = FeatureKind::Boolean,
        string $handler = BuiltinFeatureEvaluator::ID,
        string $space = self::SPACE,
        int $definitionVersion = 1,
    ): string {
        $id = (string) Str::uuid();
        $this->database->table('trf_features')->insert([
            'space_id' => $space,
            'id' => $id,
            'feature_key' => $key,
            'definition_version' => $definitionVersion,
            'kind' => $kind->value,
            'requires_context' => false,
            'handler_id' => $handler,
            'handler_version' => BuiltinFeatureEvaluator::VERSION,
            'config_schema_ref' => (new Ref('tariffler', 'schema', 'builtin'))->key(),
            'config_schema_version' => '1',
        ]);

        return $id;
    }

    private function rawTerm(string $version, string $feature, string $key): array
    {
        return [
            'space_id' => self::SPACE,
            'id' => (string) Str::uuid(),
            'version_id' => $version,
            'feature_id' => $feature,
            'feature_key' => $key,
            'rule_state' => RuleState::Enabled->value,
            'override_policy' => OverridePolicy::Forbidden->value,
            'origin_version_id' => $version,
        ];
    }

    private function assertSqlState(string $expected, callable $query): void
    {
        try {
            $query();
            self::fail("Expected PostgreSQL SQLSTATE $expected.");
        } catch (QueryException $exception) {
            self::assertSame($expected, $exception->getCode(), $exception->getMessage());
        }
    }
}
