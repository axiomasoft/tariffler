<?php

declare(strict_types=1);

namespace Tariffler\Tests\Catalog;

use DateTimeImmutable;
use Illuminate\Database\PostgresConnection;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Orchestra\Testbench\TestCase;
use Packman\Plugins\Exceptions\Graph\MissingExtensionException;
use Packman\Plugins\Laravel\PluginsServiceProvider;
use Ramsey\Uuid\Uuid;
use Symfony\Component\Process\InputStream;
use Symfony\Component\Process\Process;
use Tariffler\Core\Catalog\AssignPlan;
use Tariffler\Core\Catalog\BuiltinFeatureEvaluator;
use Tariffler\Core\Catalog\PublishPlanVersion;
use Tariffler\Core\Catalog\RetirePlanVersion;
use Tariffler\Core\Catalog\SetOverride;
use Tariffler\Core\Data\AdminProof;
use Tariffler\Core\Data\CatalogResult;
use Tariffler\Core\Data\Ref;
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
        $this->schema = $this->createSchema();
        $this->migrateCatalog($this->schema);
        $this->actor = new Ref('commerce', 'operator', 'catalog-admin');
        $this->subject = new Ref('edufy', 'school', 'school-A');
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

    public function test_fixture_migrations_and_cleanup_preserve_a_preexisting_catalog(): void
    {
        $version = $this->draft(1, self::V1);
        $isolated = $this->createSchema();
        try {
            $this->migrateCatalog($isolated);
            self::assertSame($isolated, $this->database->scalar('SELECT current_schema()'));
            self::assertTrue($this->database->scalar('SELECT to_regclass(?) IS NOT NULL', [self::PREFIX.'trf_plan_versions']));
            self::assertSame(0, $this->database->table('trf_plan_versions')->count());
            self::assertSame(0, Artisan::call('migrate:rollback', [
                '--database' => $this->database->getName(),
                '--force' => true,
            ]), Artisan::output());
            self::assertFalse($this->database->scalar('SELECT to_regclass(?) IS NOT NULL', [self::PREFIX.'trf_plan_versions']));
            self::assertFalse($this->database->scalar('SELECT to_regprocedure(?) IS NOT NULL', [self::PREFIX.'trf_guard_plan_term()']));
        } finally {
            $this->dropSchema($isolated);
            $this->database->statement("SET search_path TO {$this->schema}");
        }

        self::assertSame($version, $this->versionRow($version)->id);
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
        self::assertSame('invalid_admin_proof', $this->app->make(PublishPlanVersion::class)->publish(
            self::SPACE, $v1, 1, 'v1', $this->proof(PublishPlanVersion::ACTION, self::V2, 'v1'),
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

        $retired = $this->app->make(RetirePlanVersion::class)->retire(
            self::SPACE, $v1, 1, 'retire-v1', $this->proof(RetirePlanVersion::ACTION, $v1, 'retire-v1'),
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

    public function test_retroactive_assignment_keeps_both_time_axes_and_the_stable_header(): void
    {
        $v1 = $this->draft(1, self::V1);
        $v2 = $this->draft(2, self::V2);
        self::assertSame(1, $this->publish($v1, 'v1')->policyEpoch);
        self::assertSame(2, $this->publish($v2, 'v2')->policyEpoch);
        $before = $this->assign('school-A', $v1, '2026-04-01', '2026-05-01', 0, 'contract-1');
        $after = $this->assign('school-A', $v2, '2026-04-10', '2026-04-20', 1, 'contract-2');
        self::assertSame(3, $before->policyEpoch);
        self::assertSame(4, $after->policyEpoch);
        self::assertSame($before->resultRef, $after->resultRef);
        self::assertSame(3, $this->store->epochAt(self::SPACE, $before->recordedAt));
        self::assertSame(4, $this->store->epochAt(self::SPACE, $after->recordedAt));
        self::assertSame(3, $this->store->epochAt(self::SPACE, $after->recordedAt->modify('-1 microsecond')));

        $old = $this->assignmentsAt('2026-04-15', 3)[0];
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
        self::assertSame('overlapping_segments', $this->assign('overlap', $v2, '2026-04-09', '2026-04-11', 0, 'overlap')->rejection);
        self::assertSame(1, $this->database->table('trf_assignments')->count());
        self::assertSame(4, $this->spaceEpoch());
        self::assertSame(5, $this->assign('parallel', $v1, '2026-04-09', '2026-04-11', 0, 'parallel', 'secondary')->policyEpoch);
        self::assertSame(6, $this->assign('next-month', $v2, '2026-05-01', null, 0, 'adjacent')->policyEpoch);
        self::assertSame($v2, $this->assignmentsAt('2026-05-01', 6)[0]->plan_version_id);
        self::assertCount(2, $this->assignmentsAt('2026-04-10', 6));
    }

    public function test_local_block_uses_subject_context_and_feature_without_an_assignment(): void
    {
        $journal = $this->seedFeature('journal');
        $journalV2 = $this->seedFeature('journal', definitionVersion: 2);
        $when = new DateTimeImmutable('2026-04-15Z');
        $before = $this->block('school-block', $journal, '2026-04-01', null, 0, 'block-1');
        self::assertSame(1, $before->policyEpoch);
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
            self::assertSame([1, 2, 3], $this->database->table('trf_commands')->orderBy('recorded_at')->pluck('policy_epoch')->all());
            self::assertSame([$feature], $this->database->table('trf_plan_terms')->where('version_id', $contested)->pluck('feature_id')->all());
        } finally {
            if ($this->database->transactionLevel() > 0) {
                $this->database->rollBack();
            }
            $worker->stop(0);
        }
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
        $this->assertSqlState('23505', fn () => $this->database->table('trf_commands')->insert(array_replace($entry, [
            'operation_key' => 'duplicate-epoch',
        ])));
    }

    private function createSchema(): string
    {
        $schema = 'trf_catalog_'.bin2hex(random_bytes(12));
        $this->database->statement("CREATE SCHEMA $schema");

        return $schema;
    }

    private function migrateCatalog(string $schema): void
    {
        $this->database->statement("SET search_path TO $schema");
        self::assertSame(0, Artisan::call('migrate', [
            '--database' => $this->database->getName(),
            '--force' => true,
        ]), Artisan::output());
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

    private function publish(string $id, string $key, int $revision = 1, string $space = self::SPACE): CatalogResult
    {
        return $this->app->make(PublishPlanVersion::class)->publish(
            $space, $id, $revision, $key, $this->proof(PublishPlanVersion::ACTION, $id, $key, $space),
        );
    }

    private function assign(string $key, string $version, string $from, ?string $until, int $revision, string $operation, string $slot = 'default'): CatalogResult
    {
        return $this->app->make(AssignPlan::class)->assign(
            self::SPACE, $key, $version, $this->subject, new DateTimeImmutable($from.'Z'),
            $until === null ? null : new DateTimeImmutable($until.'Z'),
            $revision, $operation, $this->proof(AssignPlan::ACTION, $key, $operation), $this->evidence, slot: $slot,
        );
    }

    private function block(string $key, string $feature, string $from, ?string $until, int $revision, string $operation): CatalogResult
    {
        return $this->app->make(SetOverride::class)->override(
            self::SPACE, $key, $this->subject, $feature, OverrideAction::LocalBlock,
            new DateTimeImmutable($from.'Z'), $until === null ? null : new DateTimeImmutable($until.'Z'),
            $revision, $operation, $this->proof(SetOverride::ACTION, $key, $operation), $this->actor, $this->evidence, 'lesson',
        );
    }

    private function proof(string $action, string $resource, string $key, string $space = self::SPACE): AdminProof
    {
        return new AdminProof($this->actor, $space, $action, $resource, $key, new DateTimeImmutable('+5 minutes'));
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
            'namespace' => 'edufy',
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
