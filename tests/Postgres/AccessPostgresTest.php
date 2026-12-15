<?php

declare(strict_types=1);

namespace Tariffler\Tests\Postgres;

use DateTimeImmutable;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\PostgresConnection;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Orchestra\Testbench\TestCase;
use Packman\Plugins\Contracts\Contributions\Extensions;
use Packman\Plugins\Laravel\PluginsServiceProvider;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Component\Process\InputStream;
use Symfony\Component\Process\Process;
use Tariffler\Core\Access\ApplyAuthorityChange;
use Tariffler\Core\Access\DecideAccess;
use Tariffler\Core\Access\ExplainAccess;
use Tariffler\Core\Catalog\AssignPlan;
use Tariffler\Core\Catalog\BuiltinFeatureEvaluator;
use Tariffler\Core\Catalog\PublishPlanVersion;
use Tariffler\Core\Catalog\RetirePlanVersion;
use Tariffler\Core\Catalog\SetOverride;
use Tariffler\Core\Contracts\AuthorityVerifier;
use Tariffler\Core\Contracts\CoverageContributor;
use Tariffler\Core\Data\AccessQuery;
use Tariffler\Core\Data\AdminProof;
use Tariffler\Core\Data\AuthorityEvidence;
use Tariffler\Core\Data\AuthorityProof;
use Tariffler\Core\Data\CanonicalJson;
use Tariffler\Core\Data\CatalogResult;
use Tariffler\Core\Data\CommandEffect;
use Tariffler\Core\Data\CommandIdentity;
use Tariffler\Core\Data\CommandReceipt;
use Tariffler\Core\Data\CoverageCandidate;
use Tariffler\Core\Data\Ref;
use Tariffler\Core\Database\CentralConnection;
use Tariffler\Core\Enums\AuthorityHeadKind;
use Tariffler\Core\Enums\CommandResultCode;
use Tariffler\Core\Enums\DecisionOutcome;
use Tariffler\Core\Enums\DecisionReason;
use Tariffler\Core\Enums\EvidenceOutcome;
use Tariffler\Core\Enums\FundingMode;
use Tariffler\Core\Enums\OverrideAction;
use Tariffler\Core\Enums\OverridePolicy;
use Tariffler\Core\Enums\RuleState;
use Tariffler\Core\Storage\CatalogStore;
use Tariffler\Core\Storage\CommandJournal;
use Tariffler\Core\TarifflerServiceProvider;
use Tariffler\Tests\Access\TestAuthorityVerifier;
use Tariffler\Tests\Consumer\CoreOnlyApplication;

require_once __DIR__.'/../../packages/core/tests/Access/Fixtures/TestAuthorityVerifier.php';
require_once __DIR__.'/../Consumer/CoreOnlyApplication.php';

final class AccessPostgresTest extends TestCase
{
    private const string PREFIX = 'access_';

    private const string SPACE = 'e1300000-0000-4000-8000-000000000001';

    private const string MOVEMENT = 'e1300000-0000-4000-8000-000000000002';

    private CatalogStore $catalog;

    private PostgresConnection $database;

    private PostgresConnection $primary;

    private string $schema;

    private Ref $actor;

    private Ref $viewer;

    private Ref $source;

    private Ref $subject;

    private Ref $space;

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
        $this->primary = CentralConnection::database(direct: true);
        $this->schema = 'trf_access_'.bin2hex(random_bytes(10));
        $this->database->statement('CREATE EXTENSION IF NOT EXISTS btree_gist WITH SCHEMA public');
        $this->database->statement("CREATE SCHEMA {$this->schema}");
        foreach ([$this->database, $this->primary] as $connection) {
            $connection->setTablePrefix(self::PREFIX);
            $connection->selectOne("SELECT set_config('search_path', ?, false)", [$this->schema], false);
        }
        $this->app->make('migrator')->path(dirname(__DIR__, 2).'/packages/core/database/migrations');
        self::assertSame(0, Artisan::call('migrate', ['--database' => $this->database->getName(), '--force' => true]), Artisan::output());
        $this->space = new Ref('test', 'space', strtoupper(self::SPACE));
        $this->actor = new Ref('test', 'user', 'actor');
        $this->viewer = new Ref('test', 'user', 'viewer');
        $this->source = new Ref('test', 'source', 'authority-import');
        $this->subject = new Ref('test', 'school', 'student');
        $this->verifier = new TestAuthorityVerifier;
        $this->database->table('trf_spaces')->insert([
            'id' => self::SPACE, 'seller_namespace' => 'test', 'seller_type' => 'seller', 'seller_external_id' => 'school',
            'environment' => 'test', 'namespace' => 'test', 'space_key' => 'main',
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

    public function test_s1_core_only_keeps_v1_and_reads_without_writing(): void
    {
        $this->grantAccess();
        CoreOnlyApplication::assertConfigured($this->app);
        [$plan, $feature] = $this->catalogFixture(requiresContext: true);
        $v1 = $this->publish($plan, $feature, 1, RuleState::Enabled);
        $assignment = $this->assign('school', $v1, 'school');
        $before = $this->assertReadOnly(fn () => $this->app->make(DecideAccess::class)->decide($this->accessQuery('school')));
        self::assertSame(DecisionOutcome::Allow, $before->outcome);
        self::assertSame($v1, $before->planVersionId);
        self::assertSame($assignment->resultRef, $before->assignmentId);

        $v2 = $this->publish($plan, $feature, 2, RuleState::Denied);
        self::assertNotSame($before->planVersionId, $v2);
        [$after, $explanation, $context] = $this->assertReadOnly(fn () => [
            $this->app->make(DecideAccess::class)->decide($this->accessQuery('school')),
            $this->app->make(ExplainAccess::class)->explain($this->accessQuery('school')),
            $this->app->make(DecideAccess::class)->decide($this->accessQuery()),
        ]);
        foreach ([$after, $explanation] as $decision) {
            self::assertSame(DecisionReason::Allowed, $decision->reason);
            self::assertSame($v1, $decision->planVersionId);
            self::assertSame($before->assignmentRevisionId, $decision->assignmentRevisionId);
            self::assertSame($before->termId, $decision->termId);
            self::assertSame($before->metadata['terms_digest'], $decision->metadata['terms_digest']);
        }
        self::assertSame(DecisionOutcome::Unresolved, $context->outcome);
        self::assertSame(DecisionReason::ContextRequired, $context->reason);
        self::assertSame([], $this->app->make(Extensions::class)->resolve(CoverageContributor::class));
    }

    public function test_history_uses_both_axes_and_redacts_for_the_current_viewer(): void
    {
        $this->grantAccess();
        [$plan, $feature] = $this->catalogFixture();
        $v1 = $this->publish($plan, $feature, 1, RuleState::Enabled);
        $past = $this->assign('school', $v1);
        $this->verifier->historicalCheckedAt = $past->recordedAt?->modify('-1 second');
        $v2 = $this->publish($plan, $feature, 2, RuleState::Denied);
        $this->assign('school', $v2, revision: 1);
        $current = $this->app->make(DecideAccess::class)->decide($this->accessQuery());
        self::assertSame(DecisionReason::RuleDenied, $current->reason);
        self::assertSame($v2, $current->planVersionId);
        $this->import(AuthorityHeadKind::Subject, 2, $this->actor, epoch: 2, blocked: true);

        $explain = $this->app->make(ExplainAccess::class);
        $effectiveAt = new DateTimeImmutable('2026-10-02T04:00:00+04:00');
        $byTime = new AccessQuery($this->space, $this->actor, $this->subject, 'journal',
            effectiveAt: $effectiveAt, knownAt: $past->recordedAt, viewer: $this->viewer);
        $byEpoch = new AccessQuery($this->space, $this->actor, $this->subject, 'journal',
            effectiveAt: $effectiveAt, knownEpoch: $past->policyEpoch, viewer: $this->viewer);

        [$historicalTime, $historicalEpoch, $revoked] = $this->assertReadOnly(fn () => [
            $explain->explain($byTime), $explain->explain($byEpoch),
            $this->app->make(DecideAccess::class)->decide($this->accessQuery()),
        ]);
        self::assertEquals($historicalTime, $historicalEpoch);
        self::assertSame(DecisionReason::Allowed, $historicalEpoch->reason);
        self::assertSame($v1, $historicalEpoch->planVersionId);
        self::assertSame(DecisionReason::AuthorityRevoked, $revoked->reason);

        $this->verifier->denyActions = [ExplainAccess::DETAILS, ExplainAccess::FUNDING, ExplainAccess::EVIDENCE];
        $redacted = $explain->explain($byEpoch);
        self::assertSame(DecisionOutcome::Allow, $redacted->outcome);
        self::assertNull($redacted->planVersionId);
        self::assertNull($redacted->termId);
        self::assertNull($redacted->scopeRef);
        self::assertSame([], $redacted->verifiedEvidences);
        self::assertSame([], $redacted->metadata);

        $this->import(AuthorityHeadKind::Subject, 2, $this->viewer, epoch: 2, blocked: true);
        self::assertSame(DecisionReason::AuthorityRevoked, $explain->explain($byEpoch)->reason);

        $this->import(AuthorityHeadKind::Subject, 3, $this->viewer, epoch: 3, blocked: false);
        $this->verifier->epoch = 3;
        $this->database->table('trf_commands')->where('policy_epoch', $past->policyEpoch)->delete();
        self::assertSame(DecisionReason::HistoryUnavailable, $explain->explain($byEpoch)->reason);
    }

    public function test_history_uses_the_published_feature_definition_at_the_requested_position_without_an_assignment(): void
    {
        $this->grantAccess();
        [$plan, $feature] = $this->catalogFixture();
        $this->publish($plan, $feature, 1, RuleState::Enabled);
        $position = $this->database->table('trf_commands')->where('operation_key', 'publish-1')->first();
        $knownAt = new DateTimeImmutable($position->recorded_at);
        $this->verifier->historicalCheckedAt = $knownAt->modify('-1 second');
        $query = new AccessQuery($this->space, $this->actor, $this->subject, 'journal',
            effectiveAt: new DateTimeImmutable('2026-10-02T00:00:00Z'), knownEpoch: (int) $position->policy_epoch);
        $byTime = new AccessQuery($this->space, $this->actor, $this->subject, 'journal',
            effectiveAt: $query->effectiveAt, knownAt: $knownAt);
        $explain = $this->app->make(ExplainAccess::class);
        $original = $explain->explain($query);
        self::assertSame(DecisionReason::NoRule, $original->reason);

        $newFeature = $this->seedFeature(requiresContext: true, version: 2);
        self::assertEquals($original, $explain->explain($query));
        $this->publish($plan, $newFeature, 2, RuleState::Enabled);
        $decide = $this->app->make(DecideAccess::class);
        [$historicalEpoch, $historicalTime, $current] = $this->assertReadOnly(fn () => [
            $explain->explain($query), $explain->explain($byTime), $decide->decide($this->accessQuery()),
        ]);
        self::assertEquals($original, $historicalEpoch);
        self::assertEquals($original, $historicalTime);
        self::assertSame(DecisionReason::ContextRequired, $current->reason);
    }

    public function test_uuid_contexts_replay_and_match_assignments_and_local_blocks(): void
    {
        $this->grantAccess();
        [$plan, $feature] = $this->catalogFixture(requiresContext: true);
        $version = $this->publish($plan, $feature, 1, RuleState::Enabled);
        $context = self::MOVEMENT;
        $upper = strtoupper($context);
        $assignment = $this->assign('school', $version, $upper);
        self::assertEquals($assignment, $this->assign('school', $version, $context));
        $segments = $this->database->table('trf_assignment_revisions');
        self::assertSame($context, $segments->value('service_context'));
        $this->assign('fallback', $version, priority: -1);
        $decide = $this->app->make(DecideAccess::class);
        self::assertSame($assignment->resultRef, $decide->decide($this->accessQuery($context))->assignmentId);

        // Rows imported before normalization still match as exact context.
        $segments->where('assignment_id', $assignment->resultRef)->update(['service_context' => $upper]);
        self::assertSame($assignment->resultRef, $decide->decide($this->accessQuery($upper))->assignmentId);

        $start = new DateTimeImmutable('2026-10-01T00:00:00Z');
        $authority = TestAuthorityVerifier::authority();
        $evidence = new Ref('test', 'evidence', 'protected-block');
        $override = $this->app->make(SetOverride::class);
        $block = function (string $context, string $key = 'block') use ($override, $feature, $start, $authority, $evidence): CatalogResult {
            $input = SetOverride::input($this->subject, $feature, OverrideAction::LocalBlock, $start, null, $authority, $evidence, $context);

            return $override->override(
                self::SPACE, $key, $this->subject, $feature, OverrideAction::LocalBlock, $start, null, 0, $key,
                $this->proof(SetOverride::ACTION, $key, $key, 0, $input), $authority, $evidence, $context,
            );
        };
        $first = $block($upper);
        self::assertNull($first->rejection);
        self::assertEquals($first, $block($context));
        $overrides = $this->database->table('trf_overrides');
        self::assertSame($context, $overrides->value('service_context'));
        self::assertSame(DecisionReason::LocalBlock, $decide->decide($this->accessQuery($context))->reason);
        $overrides->update(['service_context' => $upper]);
        self::assertSame('overlapping_segments', $block($context, 'new-block')->rejection);
        self::assertSame(DecisionReason::LocalBlock, $decide->decide($this->accessQuery($context))->reason);
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function test_assignment_rejects_overlap_with_legacy_uuid_spelling(bool $legacyContext): void
    {
        $this->grantAccess();
        [$plan, $feature] = $this->catalogFixture(requiresContext: true);
        $v1 = $this->publish($plan, $feature, 1, RuleState::Enabled);
        $v2 = $this->publish($plan, $feature, 2, RuleState::Enabled);
        $context = $legacyContext ? self::MOVEMENT : 'school';
        $this->subject = new Ref('test', 'school', self::MOVEMENT);
        $old = $this->assign('school', $v1, $context);
        $segments = $this->database->table('trf_assignment_revisions');
        (clone $segments)->where('assignment_id', $old->resultRef)->update($legacyContext
            ? ['service_context' => strtoupper($context)]
            : ['subject_ref' => CanonicalJson::encode((object) [
                'namespace' => $this->subject->namespace, 'type' => $this->subject->type, 'external_id' => strtoupper($this->subject->externalId),
            ])]);

        $start = new DateTimeImmutable('2026-10-01T00:00:00Z');
        $evidence = new Ref('test', 'evidence', 'assignment');
        $input = AssignPlan::input($v2, $this->subject, $start, null, $evidence, $context, 'school');
        $epoch = $this->database->table('trf_spaces')->value('policy_epoch');
        $result = $this->app->make(AssignPlan::class)->assign(
            self::SPACE, 'new', $v2, $this->subject, $start, null, 0, 'overlap',
            $this->proof(AssignPlan::ACTION, 'new', 'overlap', 0, $input), $evidence, $context, 'school',
        );
        self::assertSame('overlapping_segments', $result->rejection);
        self::assertSame($epoch, $this->database->table('trf_spaces')->value('policy_epoch'));
        self::assertSame(1, $segments->count());
        self::assertSame($v1, $this->app->make(DecideAccess::class)->decide($this->accessQuery($context))->planVersionId);
        self::assertNull($this->assign('school', $v2, $context, revision: 1)->rejection);
    }

    public function test_self_pay_skips_contributors_and_local_block_precedes_coverage(): void
    {
        $this->grantAccess();
        [$plan, $feature] = $this->catalogFixture();
        $v1 = $this->publish($plan, $feature, 1, RuleState::Enabled);
        $extensions = $this->app->make(Extensions::class);
        $mock = $this->createMock(Extensions::class);
        $mock->expects(self::never())->method('resolve');
        $mock->method('handler')->willReturnCallback($extensions->handler(...));
        $this->app->instance(Extensions::class, $mock);

        $basis = new Ref('test', 'basis', 'school-plan');
        $payer = new Ref('test', 'account', 'school');
        $this->assign('school', $v1, 'home', funding: FundingMode::SelfPay, basis: $basis, payer: $payer);
        $decide = $this->app->make(DecideAccess::class);
        $selfPay = $decide->decide($this->accessQuery('home'));
        self::assertSame(DecisionReason::SelfPay, $selfPay->reason);
        self::assertEquals($basis, $selfPay->includedFunding);
        self::assertEquals($basis, $selfPay->overageFunding);
        self::assertEquals($payer, $selfPay->payerRef);

        $now = new DateTimeImmutable('2026-10-01T00:00:00Z');
        $evidence = new Ref('test', 'evidence', 'protected-block');
        $authority = TestAuthorityVerifier::authority();
        $input = SetOverride::input($this->subject, $feature, OverrideAction::LocalBlock, $now, null, $authority, $evidence, 'school');
        $this->app->make(SetOverride::class)->override(
            self::SPACE, 'block', $this->subject, $feature, OverrideAction::LocalBlock, $now, null, 0, 'block',
            $this->proof(SetOverride::ACTION, 'block', 'block', 0, $input), $authority, $evidence, 'school',
        );
        self::assertSame(DecisionReason::LocalBlock, $decide->decide($this->accessQuery('school'))->reason);
    }

    public function test_tied_incompatible_assignments_are_ambiguous_and_exact_context_wins(): void
    {
        $this->grantAccess();
        [$plan, $feature] = $this->catalogFixture();
        $v1 = $this->publish($plan, $feature, 1, RuleState::Enabled);
        $v2 = $this->publish($plan, $feature, 2, RuleState::Denied);
        $this->assign('global', $v1, priority: -10);
        $this->assign('school-one', $v1, 'school');
        $decide = $this->app->make(DecideAccess::class);
        self::assertSame($v1, $decide->decide($this->accessQuery('school'))->planVersionId);

        $this->assign('school-two', $v2, 'school');
        $tied = $decide->decide($this->accessQuery('school'));
        self::assertSame(DecisionOutcome::Unresolved, $tied->outcome);
        self::assertSame(DecisionReason::AmbiguousCoverage, $tied->reason);
        self::assertNull($tied->payerRef);
    }

    public function test_a_contributed_route_uses_the_snapshot_and_rechecks_its_own_evidence(): void
    {
        $this->grantAccess();
        [$plan, $feature] = $this->catalogFixture();
        $v1 = $this->publish($plan, $feature, 1, RuleState::Enabled);
        $assignment = $this->assign('sponsor', $v1, 'sponsor');
        $route = $this->database->table('trf_assignment_revisions')->where('assignment_id', $assignment->resultRef)->sole();
        $basis = new Ref('test', 'basis', 'sponsor');
        $proof = $this->verifier->verify($this->accessQuery('school', actor: $this->viewer), DecideAccess::ACTION);
        $contributor = $this->createMock(CoverageContributor::class);
        $contributor->expects(self::exactly(2))->method('candidates')->willReturnCallback(
            static function ($query, $proofArgument, $policy) use ($route, $basis, $proof): array {
                self::assertTrue($policy->table('trf_assignment_revisions')->where('id', $route->id)->exists());

                return [new CoverageCandidate(
                    $route->id, $route->assignment_id, $route->id, $route->plan_version_id,
                    'sponsor-path', $query->beneficiary, 0, 1, 1, FundingMode::Delegated,
                    includedFunding: $basis, evidences: $proof->evidences,
                )];
            },
        );
        $extensions = $this->app->make(Extensions::class);
        $mock = $this->createMock(Extensions::class);
        $mock->method('resolve')->with(CoverageContributor::class)->willReturn([$contributor]);
        $mock->method('handler')->willReturnCallback($extensions->handler(...));
        $this->app->instance(Extensions::class, $mock);
        $decide = $this->app->make(DecideAccess::class);
        $delegated = $decide->decide($this->accessQuery('school'));
        self::assertSame(DecisionReason::Delegated, $delegated->reason);
        self::assertEquals($basis, $delegated->includedFunding);
        self::assertCount(2, $delegated->verifiedEvidences);

        $this->import(AuthorityHeadKind::Subject, 2, $this->viewer, epoch: 2, blocked: true);
        $revoked = $decide->decide($this->accessQuery('school'));
        self::assertSame(DecisionReason::AuthorityRevoked, $revoked->reason);
        self::assertNull($revoked->includedFunding);
    }

    public function test_rule_override_preserves_exact_limit_and_uses_a_half_open_utc_interval(): void
    {
        $this->grantAccess();
        [$plan, $feature] = $this->catalogFixture(kind: 'metered');
        $v1 = $this->publish($plan, $feature, 1, RuleState::Unlimited, OverridePolicy::NarrowOnly);
        $assignment = $this->assign('school', $v1);
        $authority = TestAuthorityVerifier::authority();
        $evidence = new Ref('test', 'evidence', 'narrowing');
        $start = new DateTimeImmutable('2026-10-02T04:00:00+04:00');
        $end = new DateTimeImmutable('2026-10-02T05:00:00+04:00');
        $limit = '12345678901234567890123456789012345678';
        $rule = ['limit_minor' => $limit];
        $context = strtoupper(self::MOVEMENT);
        $input = SetOverride::input(
            $this->subject, $feature, OverrideAction::NarrowLimit, $start, $end, $authority, $evidence,
            serviceContext: $context, assignmentId: $assignment->resultRef, value: $rule,
        );
        $result = $this->app->make(SetOverride::class)->override(
            self::SPACE, 'narrow', $this->subject, $feature, OverrideAction::NarrowLimit, $start, $end, 0, 'narrow',
            $this->proof(SetOverride::ACTION, 'narrow', 'narrow', 0, $input), $authority, $evidence,
            serviceContext: $context, assignmentId: $assignment->resultRef, value: $rule,
        );
        self::assertNull($result->rejection);

        $decide = $this->app->make(DecideAccess::class);
        $this->database->table('trf_overrides')->update(['service_context' => $context]);
        $atStart = $decide->decide($this->accessQuery(self::MOVEMENT));
        self::assertSame(RuleState::Limited, $atStart->ruleState);
        self::assertSame($limit, $atStart->limitMinor);
        $atEnd = $decide->decide(new AccessQuery(
            $this->space, $this->actor, $this->subject, 'journal', self::MOVEMENT, new DateTimeImmutable('2026-10-02T01:00:00Z'),
        ));
        self::assertSame(RuleState::Unlimited, $atEnd->ruleState);
        self::assertNull($atEnd->limitMinor);
    }

    public function test_proof_defaults_closed_and_stream_gap_requires_repair_without_losing_subject_revocation(): void
    {
        $query = $this->accessQuery();
        $unbound = $this->app->make(DecideAccess::class);
        self::assertSame(DecisionReason::AuthorityUnavailable, $unbound->decide($query)->reason);
        self::assertSame(DecisionReason::AuthorityUnavailable, $unbound->decide(new AccessQuery(
            $this->space, $this->actor, $this->subject, 'journal', knownEpoch: PHP_INT_MAX,
        ))->reason);
        $this->grantAccess();
        $decide = $this->app->make(DecideAccess::class);
        self::assertSame(DecisionReason::NoRule, $decide->decide($query)->reason);
        $gap = $this->import(AuthorityHeadKind::Stream, 4);
        self::assertTrue($gap->resultBody['head']['stream_gap']);
        self::assertSame(1, $gap->resultBody['head']['observed_through']);
        self::assertSame(DecisionReason::AuthorityUnavailable, $decide->decide($query)->reason);

        $this->import(AuthorityHeadKind::Subject, 4, $this->actor, epoch: 2, blocked: true);
        self::assertSame(DecisionReason::AuthorityRevoked, $decide->decide($query)->reason);
        self::assertTrue($this->import(AuthorityHeadKind::Stream, 2)->resultBody['head']['stream_gap']);
        self::assertTrue($this->import(AuthorityHeadKind::Stream, 3)->resultBody['head']['stream_gap']);
        self::assertFalse($this->import(AuthorityHeadKind::Stream, 4, operation: 'replayed-4')->resultBody['head']['stream_gap']);
        self::assertSame(DecisionReason::AuthorityRevoked, $decide->decide($query)->reason);
        $this->verifier->minimumSeq = 4;
        self::assertSame(DecisionReason::AuthorityUnavailable, $decide->decide($this->accessQuery(actor: $this->viewer))->reason);
    }

    public function test_existing_uppercase_subject_and_command_keys_still_resolve(): void
    {
        $this->grantAccess();
        $this->subject = new Ref('test', 'school', self::MOVEMENT);
        [$plan, $feature] = $this->catalogFixture();
        $v1 = $this->publish($plan, $feature, 1, RuleState::Enabled);
        $this->assign('school', $v1);
        $this->database->table('trf_assignment_revisions')->update(['subject_ref' => json_encode([
            'namespace' => 'test', 'type' => 'school', 'external_id' => strtoupper(self::MOVEMENT),
        ], JSON_THROW_ON_ERROR)]);
        self::assertSame($v1, $this->app->make(DecideAccess::class)->decide($this->accessQuery())->planVersionId);

        $identity = CommandIdentity::fromPayload($this->space, new Ref('test', 'source', self::MOVEMENT), 'legacy', self::SPACE, []);
        $this->database->table('trf_commands')->insert([
            'space_id' => self::SPACE, 'command_kind' => 'legacy', 'operation_key' => strtoupper(self::SPACE),
            'source_ref' => json_encode(['namespace' => 'test', 'type' => 'source', 'external_id' => strtoupper(self::MOVEMENT)], JSON_THROW_ON_ERROR),
            'input_digest' => $identity->inputDigest, 'result_code' => 'succeeded', 'result_ref' => strtoupper(self::MOVEMENT),
            'recorded_at' => '2026-10-01T00:00:00Z',
        ]);
        $journal = $this->app->make(CommandJournal::class);
        $original = $journal->lookup($identity);
        self::assertSame(self::MOVEMENT, $original?->resultRef);
        self::assertEquals($original, $journal->run($identity, static fn () => throw new \LogicException('The legacy command already committed.')));
    }

    public function test_publication_replays_a_committed_e12_digest_with_a_fresh_proof(): void
    {
        $this->source = new Ref('test', 'source', self::MOVEMENT);
        [$plan, $feature] = $this->catalogFixture();
        $publisher = $this->app->make(PublishPlanVersion::class);
        $draft = $this->publish($plan, $feature, 1, RuleState::Enabled);
        $input = $publisher->input(self::SPACE, $draft);
        $legacyKey = strtoupper(self::MOVEMENT);
        $legacySource = (object) ['namespace' => 'test', 'type' => 'source', 'external_id' => strtoupper(self::MOVEMENT)];
        // The E1.2 envelope used canonical JSON without UUID case folding.
        $legacyDigest = CanonicalJson::digest([
            'digest_version' => 1, 'space_id' => self::SPACE, 'actor' => $this->actor, 'source' => $legacySource,
            'kind' => PublishPlanVersion::ACTION, 'resource' => $draft, 'operation_key' => $legacyKey,
            'expected_revision' => 2, 'input' => (object) $input,
        ]);
        $journal = $this->database->table('trf_commands')->where('operation_key', 'publish-1');
        self::assertSame(1, $journal->update([
            'operation_key' => $legacyKey, 'input_digest' => $legacyDigest, 'source_ref' => CanonicalJson::encode($legacySource),
        ]));
        $identity = new CommandIdentity($this->space, $this->source, PublishPlanVersion::ACTION, $legacyKey, $legacyDigest);
        $original = $this->app->make(CommandJournal::class)->lookup($identity);
        self::assertSame(CommandResultCode::Succeeded, $original?->resultCode);

        $publish = fn (string $key, int $revision): CatalogResult => $publisher->publish(
            self::SPACE, $draft, $revision, $key, $this->proof(PublishPlanVersion::ACTION, $draft, $key, $revision, $input),
        );
        $freshProof = $this->proof(PublishPlanVersion::ACTION, $draft, $legacyKey, 2, $input);
        self::assertNotSame($legacyDigest, $freshProof->inputDigest);
        foreach ([$legacyKey, strtolower($legacyKey)] as $key) {
            $replay = $publish($key, 2);
            self::assertNull($replay->rejection);
            self::assertSame($original->resultRef, $replay->resultRef);
            self::assertSame($original->policyEpoch, $replay->policyEpoch);
            self::assertEquals($original->recordedAt, $replay->recordedAt);
        }
        self::assertSame('idempotency_conflict', $publish($legacyKey, 3)->rejection);
        self::assertSame(1, $this->database->table('trf_commands')->count());
        self::assertEquals($original, $this->app->make(CommandJournal::class)->lookup($identity));
        self::assertSame($original->policyEpoch, (int) $this->database->table('trf_spaces')->value('policy_epoch'));
    }

    public function test_rejected_publication_replays_after_its_draft_is_deleted(): void
    {
        [$plan, $feature] = $this->catalogFixture();
        $base = $this->publish($plan, $feature, 1, RuleState::Enabled);
        $draft = $this->catalog->createDraft(self::SPACE, $plan, 2, $base);
        $retirer = $this->app->make(RetirePlanVersion::class);
        self::assertNull($retirer->retire(self::SPACE, $base, 2, 'retire', $this->proof(
            RetirePlanVersion::ACTION, $base, 'retire', 2, [],
        ))->rejection);

        $publisher = $this->app->make(PublishPlanVersion::class);
        $key = 'reject-publication';
        $input = $publisher->input(self::SPACE, $draft);
        $proof = $this->proof(PublishPlanVersion::ACTION, $draft, $key, 1, $input);
        $result = $publisher->publish(self::SPACE, $draft, 1, $key, $proof);
        self::assertSame('base_version_unavailable', $result->rejection);
        self::assertSame(1, $this->database->table('trf_plan_versions')->where('id', $draft)->delete());

        $journal = $this->app->make(CommandJournal::class);
        $identity = new CommandIdentity($this->space, $this->source, PublishPlanVersion::ACTION, $key, $proof->inputDigest);
        $receipt = $journal->lookup($identity);
        self::assertSame(CommandResultCode::Rejected, $receipt?->resultCode);
        self::assertSame($result->rejection, $receipt->resultBody['reason']);
        self::assertEquals($result, $publisher->publish(self::SPACE, $draft, 1, $key, $proof));
        $fresh = $this->proof(PublishPlanVersion::ACTION, $draft, $key, 1, $input);
        self::assertEquals($result, $publisher->publish(self::SPACE, $draft, 1, $key, $fresh));
        $expired = new AdminProof(
            $proof->actor, $proof->source, $proof->spaceId, $proof->action, $proof->resource, $proof->operationKey,
            $proof->inputDigest, new DateTimeImmutable('-1 second'),
        );
        self::assertSame('invalid_admin_proof', $publisher->publish(self::SPACE, $draft, 1, $key, $expired)->rejection);
        self::assertSame('invalid_admin_proof', $publisher->publish(self::SPACE, $draft, 2, $key, $proof)->rejection);
        $different = $this->proof(PublishPlanVersion::ACTION, $draft, $key, 2, $input);
        self::assertSame('idempotency_conflict', $publisher->publish(self::SPACE, $draft, 2, $key, $different)->rejection);
        self::assertEquals($receipt, $journal->lookup($identity));
        self::assertSame(3, $this->database->table('trf_commands')->count());
        self::assertSame(2, (int) $this->database->table('trf_spaces')->value('policy_epoch'));
    }

    public function test_checkpoint_requires_a_proof_for_the_exact_payload(): void
    {
        $this->grantAccess();
        $this->import(AuthorityHeadKind::Stream, 4);
        $authority = TestAuthorityVerifier::authority();
        $stream = TestAuthorityVerifier::stream();
        $resource = ApplyAuthorityChange::resource($authority, $stream);
        $input = ApplyAuthorityChange::input($authority, $stream, AuthorityHeadKind::Stream, null, 4, 1, false, '1');
        $importer = $this->app->make(ApplyAuthorityChange::class);
        $before = $this->database->table('trf_commands')->count();
        $unauthorized = $importer->apply(
            self::SPACE, $authority, $stream, AuthorityHeadKind::Stream, null, 4, 1, false, '1', 'checkpoint',
            $this->proof(ApplyAuthorityChange::ACTION, $resource, 'checkpoint', 4, $input), checkpoint: true,
        );
        self::assertSame('invalid_admin_proof', $unauthorized->resultBody['reason']);
        self::assertSame($before, $this->database->table('trf_commands')->count());

        $input['checkpoint'] = true;
        $receipt = $importer->apply(
            self::SPACE, $authority, $stream, AuthorityHeadKind::Stream, null, 4, 1, false, '1', 'checkpoint',
            $this->proof(ApplyAuthorityChange::ACTION, $resource, 'checkpoint', 4, $input), checkpoint: true,
        );
        self::assertSame(CommandResultCode::Succeeded, $receipt->resultCode);
        self::assertFalse($receipt->resultBody['head']['stream_gap']);
        self::assertEquals($this->source, Ref::fromKey($this->database->table('trf_commands')
            ->where('operation_key', 'checkpoint')->value('source_ref')));
    }

    public function test_fenced_decision_uses_the_supplied_connection_and_operation_proof(): void
    {
        $this->grantAccess();
        [$plan, $feature] = $this->catalogFixture();
        $v1 = $this->publish($plan, $feature, 1, RuleState::Enabled);
        $this->assign('school', $v1);
        $query = $this->accessQuery();
        $proof = $this->verifier->verify($query, 'reserve', 'reserve-1');
        $decide = $this->app->make(DecideAccess::class);

        $queries = [];
        DB::listen(static function (QueryExecuted $query) use (&$queries): void {
            if (str_contains(strtolower($query->sql), 'for share')) {
                $queries[] = $query;
            }
        });
        [$valid, $invalid] = $this->primary->transaction(fn () => [
            $decide->decideInTransaction($this->primary, $query, $proof, 'reserve', 'reserve-1'),
            $decide->decideInTransaction($this->primary, $query, $proof, 'reserve', 'reserve-2'),
        ]);
        self::assertSame(DecisionOutcome::Allow, $valid->outcome);
        self::assertSame(DecisionReason::AuthorityUnavailable, $invalid->reason);
        self::assertCount(3, $queries);
        self::assertStringContainsString('trf_spaces', $queries[0]->sql);
        self::assertSame('stream', $queries[1]->bindings[3]);
        self::assertSame('subject', $queries[2]->bindings[3]);
        self::assertSame($this->primary, $queries[2]->connection);
    }

    public function test_fenced_proofs_distinguish_numeric_looking_actor_and_beneficiary_ids(): void
    {
        $this->actor = new Ref('test', 'user', '1');
        $this->subject = new Ref('test', 'school', '1');
        $this->grantAccess();
        [$plan, $feature] = $this->catalogFixture();
        $version = $this->publish($plan, $feature, 1, RuleState::Enabled);
        $this->assign('school', $version);
        $query = $this->accessQuery();
        $wrongActor = $this->accessQuery(actor: new Ref('test', 'user', '01'));
        $this->import(AuthorityHeadKind::Subject, 1, $wrongActor->actor);
        $wrongSubject = new AccessQuery($this->space, $this->actor, new Ref('test', 'school', '01'), 'journal');
        $decide = $this->app->make(DecideAccess::class);

        $this->primary->transaction(function () use ($decide, $query, $wrongActor, $wrongSubject): void {
            foreach ([$query, $wrongActor, $wrongSubject] as $proofQuery) {
                $proof = $this->verifier->verify($proofQuery, 'reserve', 'operation');
                $decision = $decide->decideInTransaction($this->primary, $query, $proof, 'reserve', 'operation');
                self::assertSame($proofQuery === $query ? DecisionReason::Allowed : DecisionReason::AuthorityUnavailable, $decision->reason);
            }
        });
    }

    public function test_fenced_decision_rejects_evidence_scoped_to_a_read(): void
    {
        $this->grantAccess();
        [$plan, $feature] = $this->catalogFixture();
        $this->assign('school', $this->publish($plan, $feature, 1, RuleState::Enabled));
        $query = $this->accessQuery();
        $read = $this->verifier->verify($query, DecideAccess::ACTION);
        $proof = new AuthorityProof('reserve', $query->actor, $query->beneficiary, $query->serviceContext, 'reserve-1', $read->evidences);

        $decide = $this->app->make(DecideAccess::class);
        self::assertSame(DecisionOutcome::Allow, $decide->decide($query)->outcome);
        $decision = $this->primary->transaction(fn () => $decide->decideInTransaction($this->primary, $query, $proof, 'reserve', 'reserve-1'));
        self::assertSame(DecisionOutcome::Unresolved, $decision->outcome);
        self::assertSame(DecisionReason::AuthorityUnavailable, $decision->reason);
    }

    public function test_fenced_decision_rechecks_expiration_after_waiting_for_a_head(): void
    {
        $this->grantAccess();
        [$plan, $feature] = $this->catalogFixture();
        $this->assign('school', $this->publish($plan, $feature, 1, RuleState::Enabled));
        $query = $this->accessQuery();
        $decide = $this->app->make(DecideAccess::class);
        $pid = (string) $this->primary->scalar('SELECT pg_backend_pid()', [], false);
        $pipe = new InputStream;
        $worker = new Process([
            PHP_BINARY, dirname(__DIR__, 2).'/packages/core/tests/Access/Fixtures/authority-lock-worker.php',
            $this->schema, self::PREFIX, self::SPACE, $pid,
        ], input: $pipe, timeout: 10);
        $worker->start();

        try {
            self::assertTrue($worker->waitUntil(static fn (string $type, string $output): bool => str_contains($output, "locked\n")), $worker->getErrorOutput());
            $now = CommandJournal::now($this->primary);
            $expires = $now->modify('+1 second');
            $evidence = new AuthorityEvidence(
                TestAuthorityVerifier::authority(), TestAuthorityVerifier::stream(), TestAuthorityVerifier::subject($this->actor),
                1, 1, $now, $expires, 'reserve', EvidenceOutcome::Allow,
            );
            $proof = new AuthorityProof('reserve', $query->actor, $query->beneficiary, $query->serviceContext, 'reserve-1', [$evidence]);
            $pipe->write(CatalogStore::timestamp($expires)."\n");
            $pipe->close();
            self::assertTrue($worker->isRunning(), $worker->getErrorOutput());

            $decision = $this->primary->transaction(function () use ($decide, $query, $proof) {
                $this->primary->statement("SET LOCAL lock_timeout = '5s'");

                return $decide->decideInTransaction($this->primary, $query, $proof, 'reserve', 'reserve-1');
            });
            self::assertSame(0, $worker->wait(), $worker->getErrorOutput());
            self::assertSame(DecisionOutcome::Unresolved, $decision->outcome);
            self::assertSame(DecisionReason::AuthorityUnavailable, $decision->reason);
        } finally {
            $worker->stop(0);
        }
    }

    #[TestWith(['{"value": 12345678901234567890123456789012345678}', 'succeeded', true])]
    #[TestWith(['{"value": 12345678901234567890123456789012345679}', 'idempotency_conflict', false])]
    public function test_concurrent_journal_key_waits_and_only_the_winner_writes(string $input, string $expected, bool $replayed): void
    {
        $journal = $this->app->make(CommandJournal::class);
        $identity = $this->identity('{"value": 12345678901234567890123456789012345678}');
        $pipe = new InputStream;
        $worker = new Process([
            PHP_BINARY, dirname(__DIR__, 2).'/packages/core/tests/Access/Fixtures/journal-worker.php',
            $this->schema, self::PREFIX, self::SPACE, $input,
        ], input: $pipe, timeout: 10);
        $worker->start();
        try {
            self::assertTrue($worker->waitUntil(static fn (string $type, string $output): bool => str_contains($output, "\n")));
            $pid = (int) trim($worker->getOutput());
            self::assertGreaterThan(0, $pid, $worker->getErrorOutput());
            $this->database->beginTransaction();
            $winner = $journal->run($identity, function (PostgresConnection $connection): CommandEffect {
                $this->seedPlan(self::MOVEMENT, $connection);

                return new CommandEffect(ref: strtoupper(self::MOVEMENT), body: [
                    'exact' => '12345678901234567890123456789012345678', 'position' => PHP_INT_MAX,
                ]);
            });
            self::assertNull($journal->lookup($identity));
            $pipe->write("run\n");
            $pipe->close();
            $deadline = microtime(true) + 4;
            do {
                $worker->isRunning();
                $this->primary->select('SELECT pg_stat_clear_snapshot()');
                $waiting = $this->primary->scalar(
                    "SELECT EXISTS (SELECT 1 FROM pg_stat_activity WHERE pid = ? AND wait_event_type = 'Lock')", [$pid], false,
                );
                if (! $waiting) {
                    usleep(20_000);
                }
            } while (! $waiting && microtime(true) < $deadline);
            self::assertTrue($waiting, $worker->getErrorOutput());

        } catch (\Throwable $exception) {
            if ($this->database->transactionLevel() > 0) {
                $this->database->rollBack();
            }
            $worker->stop(0);

            throw $exception;
        }
        $this->database->commit();

        try {
            self::assertSame(0, $worker->wait(), $worker->getErrorOutput());
            [, $json] = explode("\n", trim($worker->getOutput()), 2);
            $result = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
            self::assertSame($expected, $result['result']);
            self::assertSame($replayed, $result['replayed']);
            self::assertSame($replayed ? self::MOVEMENT : null, $result['ref']);
            $lookup = $this->assertReadOnly(fn () => $journal->lookup($identity), expectSnapshot: false);
            $repeat = $journal->run($identity, static fn () => throw new \LogicException('The command already committed.'));
            self::assertSame($winner->resultBody, $repeat->resultBody);
            self::assertSame((string) PHP_INT_MAX, $repeat->resultBody['position']);
            self::assertEquals($lookup, $repeat);
            self::assertSame(1, $this->database->table('trf_plans')->count());
            self::assertSame(1, $this->database->table('trf_commands')->count());
            self::assertEquals($identity->source, Ref::fromKey($this->database->table('trf_commands')->sole()->source_ref));
        } finally {
            $worker->stop(0);
        }
    }

    public function test_lock_timeout_retries_only_the_owned_transaction_and_rollback_leaves_key_reusable(): void
    {
        $identity = $this->identity('{"payload": "same"}');
        $journal = $this->app->make(CommandJournal::class);
        $this->primary->beginTransaction();
        $this->primary->table('trf_spaces')->where('id', self::SPACE)->lockForUpdate()->first();
        Config::set('tariffler.lock_timeout_ms', 10);
        Config::set('tariffler.retry', ['max_attempts' => 2, 'backoff_ms' => 0]);
        $attempts = 0;
        $watch = true;
        DB::listen(static function (QueryExecuted $query) use (&$attempts, &$watch): void {
            if ($watch && str_starts_with($query->sql, 'SET TRANSACTION ISOLATION LEVEL READ COMMITTED')) {
                $attempts++;
            }
        });
        $effect = static fn (): CommandEffect => new CommandEffect;

        try {
            self::assertSame(CommandResultCode::Busy, $journal->run($identity, $effect)->resultCode);
            self::assertSame(2, $attempts);
            $this->database->beginTransaction();
            try {
                $journal->run($identity, $effect);
                self::fail('A nested journal cannot return busy in place of the outer owner.');
            } catch (QueryException $exception) {
                self::assertSame('55P03', $exception->getCode());
            } finally {
                $this->database->rollBack();
            }
            self::assertSame(2, $attempts);
        } finally {
            $watch = false;
            $this->primary->rollBack();
        }
        self::assertNull($journal->lookup($identity));
        self::assertSame(CommandResultCode::Succeeded, $journal->run($identity, $effect)->resultCode);
        self::assertSame(1, $this->database->table('trf_commands')->count());
    }

    private function grantAccess(): void
    {
        $this->app->instance(AuthorityVerifier::class, $this->verifier);
        $this->import(AuthorityHeadKind::Stream, 1);
        $this->import(AuthorityHeadKind::Subject, 1, $this->actor);
        $this->import(AuthorityHeadKind::Subject, 1, $this->viewer);
    }

    private function import(
        AuthorityHeadKind $kind, int $seq, ?Ref $actor = null, int $epoch = 1, bool $blocked = false, ?string $operation = null,
    ): CommandReceipt {
        $authority = TestAuthorityVerifier::authority();
        $stream = TestAuthorityVerifier::stream();
        $subject = $actor === null ? null : TestAuthorityVerifier::subject($actor);
        $operation ??= $kind->value.'-'.$seq.'-'.($actor?->externalId ?? 'all');
        $input = ApplyAuthorityChange::input($authority, $stream, $kind, $subject, $seq, $epoch, $blocked, '1');
        $receipt = $this->app->make(ApplyAuthorityChange::class)->apply(
            self::SPACE, $authority, $stream, $kind, $subject, $seq, $epoch, $blocked, '1', $operation,
            $this->proof(ApplyAuthorityChange::ACTION, ApplyAuthorityChange::resource($authority, $stream, $subject), $operation, $seq, $input),
        );
        self::assertSame(CommandResultCode::Succeeded, $receipt->resultCode);

        return $receipt;
    }

    private function accessQuery(?string $context = null, ?Ref $actor = null): AccessQuery
    {
        return new AccessQuery($this->space, $actor ?? $this->actor, $this->subject, 'journal', $context,
            new DateTimeImmutable('2026-10-02T00:00:00Z'), seller: new Ref('test', 'seller', 'school'), environment: 'test');
    }

    /** @return array{string, string} */
    private function catalogFixture(bool $requiresContext = false, string $kind = 'boolean'): array
    {
        $plan = (string) Str::uuid();
        $this->seedPlan($plan, $this->database);

        return [$plan, $this->seedFeature($requiresContext, $kind)];
    }

    private function seedFeature(bool $requiresContext, string $kind = 'boolean', int $version = 1): string
    {
        $feature = (string) Str::uuid();
        $this->database->table('trf_features')->insert([
            'space_id' => self::SPACE, 'id' => $feature, 'feature_key' => 'journal', 'definition_version' => $version,
            'kind' => $kind, 'requires_context' => $requiresContext, 'handler_id' => BuiltinFeatureEvaluator::ID,
            'handler_version' => '1', 'config_schema_ref' => (new Ref('test', 'schema', 'builtin'))->key(), 'config_schema_version' => '1',
        ]);

        return $feature;
    }

    private function seedPlan(string $id, PostgresConnection $connection): void
    {
        $connection->table('trf_plans')->insert([
            'space_id' => self::SPACE, 'id' => $id, 'plan_key' => 'school', 'family_key' => 'test', 'title' => 'Journal',
        ]);
    }

    private function publish(
        string $plan, string $feature, int $revision, RuleState $state, OverridePolicy $override = OverridePolicy::Forbidden,
    ): string {
        $draft = $this->catalog->createDraft(self::SPACE, $plan, $revision, terms: [
            'journal' => ['featureId' => $feature, 'ruleState' => $state, 'overridePolicy' => $override],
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
        string $id, string $version, ?string $context = null, int $revision = 0, int $priority = 0,
        FundingMode $funding = FundingMode::None, ?Ref $basis = null, ?Ref $payer = null,
    ): CatalogResult {
        $start = new DateTimeImmutable('2026-10-01T00:00:00Z');
        $evidence = new Ref('test', 'evidence', 'assignment');
        $operation = 'assign-'.$id.'-'.$revision;
        $input = AssignPlan::input(
            $version, $this->subject, $start, null, $evidence, $context, $id, $priority, $funding,
            includedBasis: $basis, overageBasis: $basis, payer: $payer,
        );
        $result = $this->app->make(AssignPlan::class)->assign(
            self::SPACE, $id, $version, $this->subject, $start, null, $revision, $operation,
            $this->proof(AssignPlan::ACTION, $id, $operation, $revision, $input),
            $evidence, $context, $id, $priority, $funding, includedBasis: $basis, overageBasis: $basis, payer: $payer,
        );
        self::assertNull($result->rejection);

        return $result;
    }

    private function proof(string $action, string $resource, string $key, int $revision, array $input): AdminProof
    {
        return new AdminProof(
            $this->actor, $this->source, strtoupper(self::SPACE), $action, $resource, $key,
            AdminProof::digest($this->actor, $this->source, self::SPACE, $action, $resource, $key, $revision, $input),
            new DateTimeImmutable('+5 minutes'),
        );
    }

    private function identity(string $json): CommandIdentity
    {
        return CommandIdentity::fromJson($this->space, new Ref('test', 'source', 'journal-worker'), 'publish_fixture', 'publish-8', $json);
    }

    private function assertReadOnly(callable $read, bool $expectSnapshot = true): mixed
    {
        $commands = $this->database->table('trf_commands')->count();
        $epoch = $this->database->table('trf_spaces')->where('id', self::SPACE)->value('policy_epoch');
        $sql = [];
        $listening = true;
        DB::listen(static function (QueryExecuted $query) use (&$sql, &$listening): void {
            if ($listening) {
                $sql[] = $query->sql;
            }
        });
        $value = $read();
        $listening = false;

        self::assertNotEmpty($sql);
        if ($expectSnapshot) {
            self::assertContains('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ READ ONLY', $sql);
        }
        foreach ($sql as $statement) {
            self::assertMatchesRegularExpression('/^(?:select|set transaction)\b/i', $statement);
            self::assertDoesNotMatchRegularExpression('/\b(?:insert|update|delete|truncate|merge|for share)\b/i', $statement);
        }
        self::assertSame($commands, $this->database->table('trf_commands')->count());
        self::assertSame($epoch, $this->database->table('trf_spaces')->where('id', self::SPACE)->value('policy_epoch'));

        return $value;
    }
}
