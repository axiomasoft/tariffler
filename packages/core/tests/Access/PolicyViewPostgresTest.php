<?php

declare(strict_types=1);

namespace Tariffler\Core\Tests\Access;

use DateTimeImmutable;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\PostgresConnection;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Orchestra\Testbench\TestCase;
use Packman\Plugins\Laravel\PluginsServiceProvider;
use Tariffler\Core\Access\ApplyAuthorityChange;
use Tariffler\Core\Access\DecideAccess;
use Tariffler\Core\Access\ExplainAccess;
use Tariffler\Core\Access\PolicyView;
use Tariffler\Core\Catalog\AssignPlan;
use Tariffler\Core\Catalog\BuiltinFeatureEvaluator;
use Tariffler\Core\Catalog\PublishPlanVersion;
use Tariffler\Core\Contracts\AuthorityVerifier;
use Tariffler\Core\Data\AccessQuery;
use Tariffler\Core\Data\AdminProof;
use Tariffler\Core\Data\CanonicalJson;
use Tariffler\Core\Data\CatalogResult;
use Tariffler\Core\Data\CommandReceipt;
use Tariffler\Core\Data\Ref;
use Tariffler\Core\Enums\AuthorityHeadKind;
use Tariffler\Core\Enums\CommandResultCode;
use Tariffler\Core\Enums\DecisionOutcome;
use Tariffler\Core\Enums\DecisionReason;
use Tariffler\Core\Enums\RuleState;
use Tariffler\Core\Storage\CatalogStore;
use Tariffler\Core\Storage\CommandJournal;
use Tariffler\Core\TarifflerServiceProvider;
use Tariffler\Tests\Access\TestAuthorityVerifier;

require_once __DIR__.'/Fixtures/TestAuthorityVerifier.php';

final class PolicyViewPostgresTest extends TestCase
{
    private const string PREFIX = 'pv_';

    private const string SPACE = 'f0700000-0000-4000-8000-000000000001';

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
        $this->schema = 'trf_pv_'.bin2hex(random_bytes(10));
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

    public function test_j6_keeps_v1_after_v2_publish_rectifies_only_segment_and_captures_autonomous_input(): void
    {
        $this->grantAccess();
        [$plan, $feature] = $this->catalogFixture(requiresContext: true);

        // Publish v1 (enabled) and assign v1 starting April 1.
        $v1 = $this->publish($plan, $feature, 1, RuleState::Enabled);
        $assignStart = new DateTimeImmutable('2026-04-01T00:00:00Z');
        $assign1 = $this->assign('main-assign', $v1, $assignStart, null, 'school', revision: 0);
        $epochBeforeRectify = (int) $assign1->policyEpoch;
        self::assertSame(5, $epochBeforeRectify);

        // Publish v2 (denied) without changing the active assignment -> still v1 on April 15.
        $v2 = $this->publish($plan, $feature, 2, RuleState::Denied);
        $epochV2Published = (int) $this->database->table('trf_spaces')->where('id', self::SPACE)->value('policy_epoch');
        self::assertSame(6, $epochV2Published);

        // Align authority proof epoch check with April 15 historical window.
        $this->verifier->historicalCheckedAt = $assign1->recordedAt?->modify('-1 second');
        $apr15 = new DateTimeImmutable('2026-04-15T00:00:00Z');
        $apr09 = new DateTimeImmutable('2026-04-09T00:00:00Z');
        $apr20 = new DateTimeImmutable('2026-04-20T00:00:00Z');

        // Advance to epoch 7 via a third published version (v3 enabled) so epoch numbers match J6 (7 and 8).
        $v3 = $this->publish($plan, $feature, 3, RuleState::Enabled);
        $epoch7 = (int) $this->database->table('trf_spaces')->where('id', self::SPACE)->value('policy_epoch');
        self::assertSame(7, $epoch7);

        $decide = $this->app->make(DecideAccess::class);
        $explain = $this->app->make(ExplainAccess::class);

        $qEpoch7 = $this->accessQuery('school', $apr15, knownEpoch: $epoch7);
        $snap7 = PolicyView::snapshot($this->catalog, function (PostgresConnection $db) use ($qEpoch7, $epoch7): array {
            $now = CommandJournal::now($db);
            $pv = PolicyView::at($db, $this->catalog, $qEpoch7, $epoch7, $now);
            self::assertNotNull($pv);

            return $pv->capture($qEpoch7);
        });

        // Rectify ONLY [2026-04-10, 2026-04-20) to v3 in epoch 8.
        $rectStart = new DateTimeImmutable('2026-04-10T00:00:00Z');
        $rectEnd = new DateTimeImmutable('2026-04-20T00:00:00Z');
        $rect = $this->assign('main-assign', $v3, $rectStart, $rectEnd, 'school', revision: 1);
        $epoch8 = (int) $rect->policyEpoch;
        self::assertSame(8, $epoch8);

        $commandsBeforeReads = $this->database->table('trf_commands')->count();
        $sqlLog = [];
        $listening = true;
        DB::listen(static function (QueryExecuted $q) use (&$sqlLog, &$listening): void {
            if ($listening) {
                $sqlLog[] = $q->sql;
            }
        });

        // Verify v1 still wins at epoch 7 (after v2 published), and at epoch 8 OUTSIDE [10,20).
        $dec7 = $decide->decide($this->accessQuery('school', $apr15, knownEpoch: $epoch7));
        $exp7 = $explain->explain($this->accessQuery('school', $apr15, knownEpoch: $epoch7));
        $dec8Inside = $decide->decide($this->accessQuery('school', $apr15, knownEpoch: $epoch8));
        $dec8Before = $decide->decide($this->accessQuery('school', $apr09, knownEpoch: $epoch8));
        $dec8AtEnd = $decide->decide($this->accessQuery('school', $apr20, knownEpoch: $epoch8));
        // E1.3/context: missing required service_context -> context_required, no write.
        $missingCtx = $decide->decide($this->accessQuery(null, $apr15, knownEpoch: $epoch8));
        $listening = false;

        self::assertSame(DecisionOutcome::Allow, $dec7->outcome);
        self::assertSame($v1, $dec7->planVersionId);
        self::assertSame($v1, $exp7->planVersionId);
        self::assertNotSame($v2, $dec7->planVersionId);
        self::assertSame($epoch7, $dec7->policyEpoch);

        self::assertSame(DecisionOutcome::Allow, $dec8Inside->outcome);
        self::assertSame($v3, $dec8Inside->planVersionId);
        self::assertSame($epoch8, $dec8Inside->policyEpoch);

        // Outside [10,20) stays v1 in epoch 8 (half-open interval).
        self::assertSame($v1, $dec8Before->planVersionId);
        self::assertSame($v1, $dec8AtEnd->planVersionId);

        // E1.3/context check.
        self::assertSame(DecisionOutcome::Unresolved, $missingCtx->outcome);
        self::assertSame(DecisionReason::ContextRequired, $missingCtx->reason);

        // Zero writes during reads.
        self::assertSame($commandsBeforeReads, $this->database->table('trf_commands')->count());
        self::assertSame($epoch8, (int) $this->database->table('trf_spaces')->where('id', self::SPACE)->value('policy_epoch'));
        foreach ($sqlLog as $statement) {
            self::assertDoesNotMatchRegularExpression('/\b(?:insert|update|delete|truncate|merge)\b/i', $statement);
        }

        // Autonomous snapshot captured at epoch 7 is pure JSON, invariant to timezone change, zero DB queries.
        $encoded = CanonicalJson::encode($snap7);
        $prevTz = date_default_timezone_get();
        $replaySql = [];
        DB::listen(static function (QueryExecuted $q) use (&$replaySql): void {
            $replaySql[] = $q->sql;
        });
        try {
            date_default_timezone_set('America/New_York');
            /** @var array<string, mixed> $replayed */
            $replayed = json_decode($encoded, true, flags: JSON_THROW_ON_ERROR);
        } finally {
            date_default_timezone_set($prevTz);
        }

        self::assertSame([], $replaySql);
        self::assertSame($epoch7, $replayed['known_epoch']);
        self::assertSame(CatalogStore::timestamp($apr15), $replayed['effective_at']);
        self::assertSame(self::SPACE, $replayed['space_id']);
        self::assertFalse($replayed['requires_context']);
        self::assertFalse($replayed['locally_blocked']);
        self::assertCount(1, $replayed['assignments']);
        self::assertSame($v1, $replayed['assignments'][0]['plan_version_id']);
        self::assertSame($assign1->resultRef, $replayed['assignments'][0]['assignment_id']);
        self::assertSame($dec7->metadata['terms_digest'], $replayed['assignments'][0]['terms_digest']);
        self::assertSame(RuleState::Enabled->value, $replayed['assignments'][0]['term']['rule_state']);
        self::assertTrue($replayed['assignments'][0]['term']['requires_context']);
    }

    public function test_rejects_mixed_inputs_and_missing_history_never_falls_back_to_current_allow(): void
    {
        $this->grantAccess();
        [$plan, $feature] = $this->catalogFixture();
        $v1 = $this->publish($plan, $feature, 1, RuleState::Enabled);
        $this->assign('main-assign', $v1, new DateTimeImmutable('2026-04-01T00:00:00Z'), null, 'school');
        $currentEpoch = (int) $this->database->table('trf_spaces')->where('id', self::SPACE)->value('policy_epoch');
        $decide = $this->app->make(DecideAccess::class);

        // Mixed knownAt + knownEpoch rejected at AccessQuery construction.
        $thrown = false;
        try {
            new AccessQuery(
                $this->space, $this->actor, $this->subject, 'journal', 'school',
                new DateTimeImmutable('2026-04-15T00:00:00Z'),
                knownAt: new DateTimeImmutable('2026-04-15T00:00:00Z'),
                knownEpoch: 1,
            );
        } catch (InvalidArgumentException) {
            $thrown = true;
        }
        self::assertTrue($thrown);

        // Mismatched space rejected by PolicyView::capture().
        $otherSpaceQuery = new AccessQuery(
            new Ref('test', 'space', 'f0700000-0000-4000-8000-000000000099'),
            $this->actor, $this->subject, 'journal', 'school',
            new DateTimeImmutable('2026-04-15T00:00:00Z'),
        );
        $mismatchThrown = false;
        try {
            PolicyView::snapshot($this->catalog, function (PostgresConnection $db) use ($currentEpoch, $otherSpaceQuery): void {
                $pv = PolicyView::at($db, $this->catalog, $this->accessQuery('school', new DateTimeImmutable('2026-04-15T00:00:00Z')), $currentEpoch, CommandJournal::now($db));
                self::assertNotNull($pv);
                $pv->capture($otherSpaceQuery);
            });
        } catch (InvalidArgumentException) {
            $mismatchThrown = true;
        }
        self::assertTrue($mismatchThrown);

        // Future knownEpoch -> null / HistoryUnavailable.
        $futureEpoch = $decide->decide($this->accessQuery('school', new DateTimeImmutable('2026-04-15T00:00:00Z'), knownEpoch: $currentEpoch + 5));
        self::assertSame(DecisionOutcome::Unresolved, $futureEpoch->outcome);
        self::assertSame(DecisionReason::HistoryUnavailable, $futureEpoch->reason);

        // Future knownAt -> null / HistoryUnavailable.
        $futureAt = new DateTimeImmutable('+10 days');
        $futureAtView = PolicyView::snapshot($this->catalog, fn (PostgresConnection $db): ?PolicyView => PolicyView::at(
            $db, $this->catalog, $this->accessQuery('school', new DateTimeImmutable('2026-04-15T00:00:00Z'), knownAt: $futureAt),
            $currentEpoch, CommandJournal::now($db),
        ));
        self::assertNull($futureAtView);
        $futureDecision = $decide->decide($this->accessQuery('school', new DateTimeImmutable('2026-04-15T00:00:00Z'), knownAt: $futureAt));
        self::assertSame(DecisionOutcome::Unresolved, $futureDecision->outcome);
        self::assertSame(DecisionReason::HistoryUnavailable, $futureDecision->reason);

        // Date before any history -> never falls back to current allow.
        $beforeHistory = new DateTimeImmutable('2020-01-01T00:00:00Z');
        $this->verifier->historicalCheckedAt = $beforeHistory->modify('-1 second');
        $beforeView = PolicyView::snapshot($this->catalog, fn (PostgresConnection $db): ?PolicyView => PolicyView::at(
            $db, $this->catalog, $this->accessQuery('school', new DateTimeImmutable('2026-04-15T00:00:00Z'), knownAt: $beforeHistory),
            $currentEpoch, CommandJournal::now($db),
        ));
        self::assertNotNull($beforeView);
        self::assertSame(0, $beforeView->knownEpoch);
        $noHistoryExplain = $this->app->make(ExplainAccess::class)->explain(
            $this->accessQuery('school', new DateTimeImmutable('2026-04-15T00:00:00Z'), knownAt: $beforeHistory),
        );
        self::assertSame(DecisionOutcome::Unresolved, $noHistoryExplain->outcome);
        self::assertSame(DecisionReason::HistoryUnavailable, $noHistoryExplain->reason);
        $noHistoryDecide = $decide->decide($this->accessQuery('school', new DateTimeImmutable('2026-04-15T00:00:00Z'), knownAt: $beforeHistory));
        self::assertSame(DecisionOutcome::Unresolved, $noHistoryDecide->outcome);
        self::assertSame(DecisionReason::AuthorityUnavailable, $noHistoryDecide->reason);

        // Deleted command history row -> PolicyView::at() returns null and HistoryUnavailable.
        $this->database->table('trf_commands')->where('policy_epoch', $currentEpoch)->delete();
        $deletedEpoch = $this->app->make(ExplainAccess::class)->explain(
            $this->accessQuery('school', new DateTimeImmutable('2026-04-15T00:00:00Z'), knownEpoch: $currentEpoch),
        );
        self::assertSame(DecisionOutcome::Unresolved, $deletedEpoch->outcome);
        self::assertSame(DecisionReason::HistoryUnavailable, $deletedEpoch->reason);
    }

    public function test_policy_view_caches_reads_resets_unresolved_flag_and_rejects_nested_snapshot(): void
    {
        $this->grantAccess();
        [$plan, $feature] = $this->catalogFixture(requiresContext: true);
        $v1 = $this->publish($plan, $feature, 1, RuleState::Enabled);
        $this->assign('cache-assign', $v1, new DateTimeImmutable('2026-04-01T00:00:00Z'), null, 'school');
        $epoch = (int) $this->database->table('trf_spaces')->where('id', self::SPACE)->value('policy_epoch');
        $query = $this->accessQuery('school', new DateTimeImmutable('2026-04-15T00:00:00Z'));

        $nestedRejected = false;
        $this->database->transaction(function () use (&$nestedRejected): void {
            try {
                PolicyView::snapshot($this->catalog, static fn (): bool => true);
            } catch (\LogicException) {
                $nestedRejected = true;
            }
        });
        self::assertTrue($nestedRejected);

        PolicyView::snapshot($this->catalog, function (PostgresConnection $db) use ($query, $epoch, $v1): void {
            $pv = PolicyView::at($db, $this->catalog, $query, $epoch, CommandJournal::now($db));
            self::assertNotNull($pv);

            $pv->reportUnresolvedCoverageChain();
            self::assertTrue($pv->hasUnresolvedCoverageChain());
            $pv->resetUnresolvedCoverageChain();
            self::assertFalse($pv->hasUnresolvedCoverageChain());

            $firstAssignments = $pv->assignments($query);
            $firstTerm = $pv->term($v1, 'journal');
            self::assertNotNull($firstTerm);
            $firstDigest = $pv->versionDigest($v1);
            $firstReqCtx = $pv->termRequiresContext($firstTerm);

            $repeatSql = [];
            $listening = true;
            DB::listen(static function (QueryExecuted $q) use (&$repeatSql, &$listening): void {
                if ($listening) {
                    $repeatSql[] = $q->sql;
                }
            });
            self::assertSame($firstAssignments, $pv->assignments($query));
            self::assertSame($firstTerm, $pv->term($v1, 'journal'));
            self::assertSame($firstDigest, $pv->versionDigest($v1));
            self::assertSame($firstReqCtx, $pv->termRequiresContext($firstTerm));
            $listening = false;

            self::assertSame([], $repeatSql);
        });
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
        ?string $context,
        DateTimeImmutable $effectiveAt,
        ?DateTimeImmutable $knownAt = null,
        ?int $knownEpoch = null,
    ): AccessQuery {
        return new AccessQuery(
            $this->space, $this->actor, $this->subject, 'journal', $context,
            effectiveAt: $effectiveAt, knownAt: $knownAt, knownEpoch: $knownEpoch,
            viewer: $this->viewer, seller: new Ref('test', 'seller', 'platform'), environment: 'test',
        );
    }

    /** @return array{string, string} */
    private function catalogFixture(bool $requiresContext = false): array
    {
        $plan = (string) Str::uuid();
        $this->database->table('trf_plans')->insert([
            'space_id' => self::SPACE, 'id' => $plan, 'plan_key' => 'school', 'family_key' => 'test', 'title' => 'School',
        ]);
        $feature = (string) Str::uuid();
        $this->database->table('trf_features')->insert([
            'space_id' => self::SPACE, 'id' => $feature, 'feature_key' => 'journal', 'definition_version' => 1,
            'kind' => 'boolean', 'requires_context' => $requiresContext, 'handler_id' => BuiltinFeatureEvaluator::ID,
            'handler_version' => '1', 'config_schema_ref' => (new Ref('test', 'schema', 'builtin'))->key(), 'config_schema_version' => '1',
        ]);

        return [$plan, $feature];
    }

    private function publish(string $plan, string $feature, int $revision, RuleState $state): string
    {
        $draft = $this->catalog->createDraft(self::SPACE, $plan, $revision, terms: [
            'journal' => ['featureId' => $feature, 'ruleState' => $state],
        ]);
        $publisher = $this->app->make(PublishPlanVersion::class);
        $key = 'publish-'.$revision;
        $result = $publisher->publish(self::SPACE, $draft, 2, $key, $this->proof(
            PublishPlanVersion::ACTION, $draft, $key, 2, $publisher->input(self::SPACE, $draft),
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
