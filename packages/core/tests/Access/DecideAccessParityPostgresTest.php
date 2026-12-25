<?php

declare(strict_types=1);

namespace Tariffler\Core\Tests\Access;

use DateTimeImmutable;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\PostgresConnection;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Orchestra\Testbench\TestCase;
use Packman\Plugins\Contracts\Contributions\Extensions;
use Packman\Plugins\Exceptions\Graph\MissingExtensionException;
use Packman\Plugins\Laravel\PluginsServiceProvider;
use Tariffler\Core\Access\ApplyAuthorityChange;
use Tariffler\Core\Access\DecideAccess;
use Tariffler\Core\Access\ExplainAccess;
use Tariffler\Core\Catalog\AssignPlan;
use Tariffler\Core\Catalog\BuiltinFeatureEvaluator;
use Tariffler\Core\Catalog\PublishPlanVersion;
use Tariffler\Core\Contracts\AuthorityVerifier;
use Tariffler\Core\Data\AccessBatchQuery;
use Tariffler\Core\Data\AccessQuery;
use Tariffler\Core\Data\AdminProof;
use Tariffler\Core\Data\CatalogResult;
use Tariffler\Core\Data\CommandReceipt;
use Tariffler\Core\Data\Ref;
use Tariffler\Core\Enums\AuthorityHeadKind;
use Tariffler\Core\Enums\CommandResultCode;
use Tariffler\Core\Enums\DecisionOutcome;
use Tariffler\Core\Enums\DecisionReason;
use Tariffler\Core\Enums\RuleState;
use Tariffler\Core\Storage\CatalogStore;
use Tariffler\Core\Storage\HandlerRegistry;
use Tariffler\Core\TarifflerServiceProvider;
use Tariffler\Tests\Access\TestAuthorityVerifier;

require_once __DIR__.'/Fixtures/TestAuthorityVerifier.php';

final class DecideAccessParityPostgresTest extends TestCase
{
    private const string PREFIX = 'dap_';

    private const string SPACE = 'f1000000-0000-4000-8000-000000000001';

    private CatalogStore $catalog;

    private PostgresConnection $database;

    private string $schema;

    private Ref $space;

    private Ref $actor;

    private Ref $viewer;

    private Ref $source;

    private Ref $subject;

    private TestAuthorityVerifier $verifier;

    protected function getPackageProviders($app): array
    {
        return [PluginsServiceProvider::class, TarifflerServiceProvider::class];
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->catalog = $this->app->make(CatalogStore::class);
        $this->database = $this->catalog->connection();
        $this->schema = 'trf_dap_'.bin2hex(random_bytes(10));
        $this->database->statement('CREATE EXTENSION IF NOT EXISTS btree_gist WITH SCHEMA public');
        $this->database->statement("CREATE SCHEMA {$this->schema}");
        $this->database->setTablePrefix(self::PREFIX);
        $this->database->selectOne("SELECT set_config('search_path', ?, false)", [$this->schema], false);
        $this->app->make('migrator')->path(dirname(__DIR__, 2).'/database/migrations');
        self::assertSame(0, Artisan::call('migrate', ['--database' => $this->database->getName(), '--force' => true]), Artisan::output());

        $this->space = new Ref('test', 'space', self::SPACE);
        $this->actor = new Ref('test', 'user', 'actor');
        $this->viewer = new Ref('test', 'user', 'viewer');
        $this->source = new Ref('test', 'source', 'authority-import');
        $this->subject = new Ref('test', 'org', 'tenant-1');
        $this->verifier = new TestAuthorityVerifier;
        $this->database->table('trf_spaces')->insert([
            'id' => self::SPACE,
            'seller_namespace' => 'test',
            'seller_type' => 'seller',
            'seller_external_id' => 'platform',
            'environment' => 'test',
            'namespace' => 'test',
            'space_key' => 'main',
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

    public function test_j6_single_and_permuted_batch_match_with_zero_writes_and_unknown_handler_fails_closed(): void
    {
        $this->grantAccess();
        [$plan, $ctxFeature, $openFeature] = $this->catalogFixture();

        $v1 = $this->publish($plan, $ctxFeature, $openFeature, 1, RuleState::Enabled, RuleState::Enabled);
        $assignStart = new DateTimeImmutable('2026-04-01T00:00:00Z');
        $assign1 = $this->assign('main-assign', $v1, $assignStart, null, 'school', revision: 0);
        $this->verifier->historicalCheckedAt = $assign1->recordedAt?->modify('-1 second');

        // Publish v2 (denied) without changing active assignment -> v1 remains active.
        $v2 = $this->publish($plan, $ctxFeature, $openFeature, 2, RuleState::Denied, RuleState::Denied);
        // Publish v3 (enabled/denied) to reach epoch 7, then rectify [10,20) in epoch 8.
        $v3 = $this->publish($plan, $ctxFeature, $openFeature, 3, RuleState::Enabled, RuleState::Denied);
        $epoch7 = (int) $this->database->table('trf_spaces')->where('id', self::SPACE)->value('policy_epoch');
        self::assertSame(7, $epoch7);

        $rect = $this->assign('main-assign', $v3, new DateTimeImmutable('2026-04-10T00:00:00Z'), new DateTimeImmutable('2026-04-20T00:00:00Z'), 'school', revision: 1);
        $epoch8 = (int) $rect->policyEpoch;
        self::assertSame(8, $epoch8);

        $apr15 = new DateTimeImmutable('2026-04-15T00:00:00Z');
        $apr20 = new DateTimeImmutable('2026-04-20T00:00:00Z');
        $decide = $this->app->make(DecideAccess::class);
        $explain = $this->app->make(ExplainAccess::class);

        $commandsBefore = $this->database->table('trf_commands')->count();
        $sqlLog = [];
        $listening = true;
        DB::listen(static function (QueryExecuted $q) use (&$sqlLog, &$listening): void {
            if ($listening) {
                $sqlLog[] = $q->sql;
            }
        });

        // Compare single vs batch in both key orders on both epochs (7 and 8).
        foreach ([$epoch7, $epoch8] as $epoch) {
            foreach ([['journal', 'reports'], ['reports', 'journal']] as $keys) {
                $batch = $decide->decideMany(new AccessBatchQuery(
                    $this->space, $this->actor, $this->subject, $keys, 'school',
                    effectiveAt: $apr15, knownEpoch: $epoch, viewer: $this->viewer,
                    seller: new Ref('test', 'seller', 'platform'), environment: 'test',
                ));
                self::assertSame($epoch, $batch->policyEpoch);
                foreach ($keys as $key) {
                    $single = $decide->decide($this->accessQuery($key, 'school', $apr15, knownEpoch: $epoch));
                    $explained = $explain->explain($this->accessQuery($key, 'school', $apr15, knownEpoch: $epoch));
                    $inBatch = $batch->get($key);
                    self::assertNotNull($inBatch);
                    self::assertEquals($single, $inBatch);
                    self::assertSame($single->outcome, $explained->outcome);
                    self::assertSame($single->reason, $explained->reason);
                    self::assertSame($single->planVersionId, $explained->planVersionId);
                    self::assertSame($single->policyEpoch, $explained->policyEpoch);
                }
            }
        }

        // E1.3/read check: v1 still wins at epoch 7 (after v2 published) and outside [10,20) at epoch 8.
        $atEpoch7 = $decide->decide($this->accessQuery('journal', 'school', $apr15, knownEpoch: $epoch7));
        self::assertSame($v1, $atEpoch7->planVersionId);
        self::assertNotSame($v2, $atEpoch7->planVersionId);
        $atEpoch8Inside = $decide->decide($this->accessQuery('journal', 'school', $apr15, knownEpoch: $epoch8));
        self::assertSame($v3, $atEpoch8Inside->planVersionId);
        $atEpoch8End = $decide->decide($this->accessQuery('journal', 'school', $apr20, knownEpoch: $epoch8));
        self::assertSame($v1, $atEpoch8End->planVersionId);

        // E1.3/context: missing required service_context -> context_required in both single and batch.
        $missingSingle = $decide->decide($this->accessQuery('journal', null, $apr15, knownEpoch: $epoch8));
        $missingBatch = $decide->decideMany(new AccessBatchQuery(
            $this->space, $this->actor, $this->subject, ['journal', 'reports'], null,
            effectiveAt: $apr15, knownEpoch: $epoch8, viewer: $this->viewer,
            seller: new Ref('test', 'seller', 'platform'), environment: 'test',
        ));
        self::assertSame(DecisionOutcome::Unresolved, $missingSingle->outcome);
        self::assertSame(DecisionReason::ContextRequired, $missingSingle->reason);
        self::assertEquals($missingSingle, $missingBatch->get('journal'));

        // Zero writes during reads.
        $listening = false;
        self::assertSame($commandsBefore, $this->database->table('trf_commands')->count());
        self::assertSame($epoch8, (int) $this->database->table('trf_spaces')->where('id', self::SPACE)->value('policy_epoch'));
        foreach ($sqlLog as $statement) {
            self::assertDoesNotMatchRegularExpression('/\b(?:insert|update|delete|truncate|merge)\b/i', $statement);
        }

        // Unknown/disabled handler version must never grant access (historical -> HistoryUnavailable; current -> throws).
        $missingExtensions = $this->createStub(Extensions::class);
        $missingExtensions->method('resolve')->willReturn([]);
        $missingExtensions->method('handler')->willThrowException(
            MissingExtensionException::handler('FeatureEvaluator', BuiltinFeatureEvaluator::ID.'@999'),
        );
        $originalExtensions = $this->app->make(Extensions::class);
        $originalHandlers = $this->app->make(HandlerRegistry::class);
        $this->app->instance(Extensions::class, $missingExtensions);
        $this->app->instance(HandlerRegistry::class, new HandlerRegistry($missingExtensions));
        $disabledDecide = $this->app->make(DecideAccess::class);

        $unknownHistorical = $disabledDecide->decide($this->accessQuery('journal', 'school', $apr15, knownEpoch: $epoch7));
        self::assertSame(DecisionOutcome::Unresolved, $unknownHistorical->outcome);
        self::assertSame(DecisionReason::HistoryUnavailable, $unknownHistorical->reason);

        $thrown = false;
        try {
            $disabledDecide->decide($this->accessQuery('journal', 'school', $apr20));
        } catch (MissingExtensionException) {
            $thrown = true;
        }
        self::assertTrue($thrown);

        // Rollback: restore handler registry and re-read both J6 epochs — assignments unchanged, zero new commands.
        $this->app->instance(Extensions::class, $originalExtensions);
        $this->app->instance(HandlerRegistry::class, $originalHandlers);
        $restoredDecide = $this->app->make(DecideAccess::class);
        self::assertEquals($atEpoch7, $restoredDecide->decide($this->accessQuery('journal', 'school', $apr15, knownEpoch: $epoch7)));
        self::assertEquals($atEpoch8Inside, $restoredDecide->decide($this->accessQuery('journal', 'school', $apr15, knownEpoch: $epoch8)));
        self::assertSame($commandsBefore, $this->database->table('trf_commands')->count());
    }

    private function grantAccess(): void
    {
        $this->app->instance(AuthorityVerifier::class, $this->verifier);
        $this->import(AuthorityHeadKind::Stream, 1);
        $this->import(AuthorityHeadKind::Subject, 1, $this->actor);
        $this->import(AuthorityHeadKind::Subject, 1, $this->viewer);
    }

    private function import(AuthorityHeadKind $kind, int $seq, ?Ref $actor = null, int $epoch = 1): CommandReceipt
    {
        $authority = TestAuthorityVerifier::authority();
        $stream = TestAuthorityVerifier::stream();
        $subject = $actor === null ? null : TestAuthorityVerifier::subject($actor);
        $operation = $kind->value.'-'.$seq.'-'.($actor?->externalId ?? 'all');
        $input = ApplyAuthorityChange::input($authority, $stream, $kind, $subject, $seq, $epoch, false, '1');
        $receipt = $this->app->make(ApplyAuthorityChange::class)->apply(
            self::SPACE, $authority, $stream, $kind, $subject, $seq, $epoch, false, '1', $operation,
            $this->proof(ApplyAuthorityChange::ACTION, ApplyAuthorityChange::resource($authority, $stream, $subject), $operation, $seq, $input),
        );
        self::assertSame(CommandResultCode::Succeeded, $receipt->resultCode);

        return $receipt;
    }

    private function accessQuery(
        string $feature,
        ?string $context,
        DateTimeImmutable $effectiveAt,
        ?int $knownEpoch = null,
    ): AccessQuery {
        return new AccessQuery(
            $this->space, $this->actor, $this->subject, $feature, $context,
            effectiveAt: $effectiveAt, knownEpoch: $knownEpoch,
            viewer: $this->viewer, seller: new Ref('test', 'seller', 'platform'), environment: 'test',
        );
    }

    /** @return array{string, string, string} */
    private function catalogFixture(): array
    {
        $plan = (string) Str::uuid();
        $this->database->table('trf_plans')->insert([
            'space_id' => self::SPACE, 'id' => $plan, 'plan_key' => 'school', 'family_key' => 'test', 'title' => 'School',
        ]);
        $ctxFeature = (string) Str::uuid();
        $openFeature = (string) Str::uuid();
        $schemaRef = (new Ref('test', 'schema', 'builtin'))->key();
        $this->database->table('trf_features')->insert([
            [
                'space_id' => self::SPACE, 'id' => $ctxFeature, 'feature_key' => 'journal', 'definition_version' => 1,
                'kind' => 'boolean', 'requires_context' => true, 'handler_id' => BuiltinFeatureEvaluator::ID,
                'handler_version' => '1', 'config_schema_ref' => $schemaRef, 'config_schema_version' => '1',
            ],
            [
                'space_id' => self::SPACE, 'id' => $openFeature, 'feature_key' => 'reports', 'definition_version' => 1,
                'kind' => 'boolean', 'requires_context' => false, 'handler_id' => BuiltinFeatureEvaluator::ID,
                'handler_version' => '1', 'config_schema_ref' => $schemaRef, 'config_schema_version' => '1',
            ],
        ]);

        return [$plan, $ctxFeature, $openFeature];
    }

    private function publish(
        string $plan,
        string $ctxFeature,
        string $openFeature,
        int $revision,
        RuleState $ctxState,
        RuleState $openState,
    ): string {
        $draft = $this->catalog->createDraft(self::SPACE, $plan, $revision, terms: [
            'journal' => ['featureId' => $ctxFeature, 'ruleState' => $ctxState],
            'reports' => ['featureId' => $openFeature, 'ruleState' => $openState],
        ]);
        $publisher = $this->app->make(PublishPlanVersion::class);
        $key = 'publish-'.$revision;
        $result = $publisher->publish(self::SPACE, $draft, 3, $key, $this->proof(
            PublishPlanVersion::ACTION, $draft, $key, 3, $publisher->input(self::SPACE, $draft),
        ));
        self::assertNull($result->rejection);

        return $draft;
    }

    private function assign(
        string $id,
        string $version,
        DateTimeImmutable $start,
        ?DateTimeImmutable $end,
        ?string $context,
        int $revision = 0,
    ): CatalogResult {
        $evidence = new Ref('test', 'evidence', 'assignment');
        $operation = 'assign-'.$id.'-'.$revision;
        $input = AssignPlan::input($version, $this->subject, $start, $end, $evidence, $context, $id);
        $result = $this->app->make(AssignPlan::class)->assign(
            self::SPACE, $id, $version, $this->subject, $start, $end, $revision, $operation,
            $this->proof(AssignPlan::ACTION, $id, $operation, $revision, $input),
            $evidence, $context, $id,
        );
        self::assertNull($result->rejection);

        return $result;
    }

    /** @param array<string, mixed> $input */
    private function proof(string $action, string $resource, string $key, int $revision, array $input): AdminProof
    {
        return new AdminProof(
            $this->actor, $this->source, self::SPACE, $action, $resource, $key,
            AdminProof::digest($this->actor, $this->source, self::SPACE, $action, $resource, $key, $revision, $input),
            new DateTimeImmutable('+5 minutes'),
        );
    }
}
