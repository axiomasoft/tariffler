<?php

declare(strict_types=1);

namespace Tariffler\Sponsorship\Tests\Coverage;

use DateTimeImmutable;
use Illuminate\Database\PostgresConnection;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Str;
use Orchestra\Testbench\TestCase;
use Packman\Plugins\Laravel\PluginsServiceProvider;
use Tariffler\Core\Access\DecideAccess;
use Tariffler\Core\Access\ExplainAccess;
use Tariffler\Core\Catalog\SetOverride;
use Tariffler\Core\Data\CoverageDecision;
use Tariffler\Core\Data\Ref;
use Tariffler\Core\Database\CentralConnection;
use Tariffler\Core\Enums\DecisionOutcome;
use Tariffler\Core\Enums\DecisionReason;
use Tariffler\Core\Enums\FundingMode;
use Tariffler\Core\Enums\OverrideAction;
use Tariffler\Core\TarifflerServiceProvider;
use Tariffler\Sponsorship\Coverage\CoverageEdge;
use Tariffler\Sponsorship\Coverage\CoveragePeriod;
use Tariffler\Sponsorship\Coverage\SetCoverage;
use Tariffler\Sponsorship\SponsorshipServiceProvider;
use Tariffler\Tests\Access\AccessReadProbe;
use Tariffler\Tests\Consumer\SponsorshipApplication;

require_once dirname(__DIR__, 4).'/tests/Consumer/SponsorshipApplication.php';
require_once dirname(__DIR__, 3).'/core/tests/Access/Fixtures/AccessReadProbe.php';

final class CoveragePostgresTest extends TestCase
{
    private PostgresConnection $database;

    private PostgresConnection $primary;

    private string $schema;

    private SponsorshipApplication $fixture;

    private AccessReadProbe $reads;

    private Ref $sponsor;

    private Ref $school;

    private Ref $student;

    protected function getPackageProviders($app): array
    {
        return [PluginsServiceProvider::class, TarifflerServiceProvider::class, SponsorshipServiceProvider::class];
    }

    protected function setUp(): void
    {
        parent::setUp();
        Config::set('tariffler.connection', null);
        $this->database = CentralConnection::database();
        $this->primary = CentralConnection::database(direct: true);
        $this->schema = 'trf_sponsorship_'.bin2hex(random_bytes(8));
        $this->database->statement('CREATE EXTENSION IF NOT EXISTS btree_gist WITH SCHEMA public');
        $this->database->statement("CREATE SCHEMA {$this->schema}");
        foreach ([$this->database, $this->primary] as $connection) {
            $connection->setTablePrefix('sponsor_');
            $connection->selectOne("SELECT set_config('search_path', ?, false)", [$this->schema], false);
        }
        $this->app->make('migrator')->path(dirname(__DIR__, 3).'/core/database/migrations');
        $this->app->make('migrator')->path(dirname(__DIR__, 2).'/database/migrations');
        self::assertSame(0, Artisan::call('migrate', ['--database' => 'pgsql::direct', '--force' => true]), Artisan::output());
        foreach (['trf_pools', 'trf_consents', 'trf_reservations', 'trf_outbox'] as $table) {
            self::assertFalse($this->database->getSchemaBuilder()->hasTable($table));
        }
        $this->reads = new AccessReadProbe($this->database->getTablePrefix());
        $this->fixture = new SponsorshipApplication($this->app);
        $this->sponsor = new Ref('test', 'sponsor', 'M1');
        $this->school = new Ref('test', 'school', 'B');
        $this->student = new Ref('test', 'student', 'studying');
    }

    public function test_s2_a_subject_revocation_preserves_the_other_adult_and_authorized_history(): void
    {
        $adultA = new Ref('test', 'adult', 'A');
        $adultB = new Ref('test', 'adult', 'B');
        $familyA = new Ref('test', 'family', 'A');
        $familyB = new Ref('test', 'family', 'B');
        $childA1 = new Ref('test', 'student', 'A1');
        $childA2 = new Ref('test', 'student', 'A2');
        $childB = new Ref('test', 'student', 'B1');
        $basisA = new Ref('test', 'basis', 'home-A');
        $basisB = new Ref('test', 'basis', 'home-B');
        $rootA = $this->fixture->assignment($familyA, context: 'home');
        $rootB = $this->fixture->assignment($familyB, context: 'home');
        foreach ([[$adultA, $childA1], [$adultA, $childA2], [$adultB, $childA1], [$adultB, $childB]] as [$adult, $child]) {
            $this->fixture->grantAccess($adult, $child, DecideAccess::ACTION, ExplainAccess::ACTION,
                ExplainAccess::DETAILS, ExplainAccess::FUNDING, ExplainAccess::EVIDENCE);
        }
        foreach ([[$childA1, $familyA, $rootA, $basisA], [$childA2, $familyA, $rootA, $basisA], [$childB, $familyB, $rootB, $basisB]] as [$child, $family, $root, $basis]) {
            $key = 'home-'.$child->externalId;
            $position = $this->fixture->set($key, new CoverageEdge(
                $root, $family, $child, $this->fixture->grantRelationship($key),
                'home', SponsorshipApplication::FEATURE, includedBasis: $basis,
            ));
            $this->fixture->requireResult($position);
        }

        $decide = $this->app->make(DecideAccess::class);
        $explain = $this->app->make(ExplainAccess::class);
        $query = $this->fixture->query($childA1, context: 'home', actor: $adultA, viewer: $adultB);
        $before = $this->reads->decision(fn () => $explain->explain($query), searchesCoverage: true);
        self::assertRoute($before, ['allow', 'delegated', 'home-A1', 'home-A', null, null]);
        self::assertSame($rootA, $before->assignmentId);
        self::assertSame(['terms_digest', 'coverage_candidates'], array_keys($before->metadata));
        self::assertNotEmpty($before->verifiedEvidences);

        $this->fixture->revokeAccess($adultA, $childA1, DecideAccess::ACTION);
        $this->fixture->revokeAccess($adultA, $childA1, ExplainAccess::ACTION);
        self::assertRoute($this->reads->decision(fn () => $decide->decide($query), searchesCoverage: false), ['deny', 'authority_revoked']);
        self::assertRoute($this->reads->decision(fn () => $explain->explain($query), searchesCoverage: false), ['deny', 'authority_revoked']);
        foreach ([
            [$childA2, $adultA, 'home-A2', 'home-A', $rootA],
            [$childA1, $adultB, 'home-A1', 'home-A', $rootA],
            [$childB, $adultB, 'home-B1', 'home-B', $rootB],
        ] as [$child, $adult, $selector, $basis, $root]) {
            $allowed = $this->reads->decision(fn () => $decide->decide(
                $this->fixture->query($child, context: 'home', actor: $adult),
            ), searchesCoverage: true);
            self::assertRoute($allowed, ['allow', 'delegated', $selector, $basis]);
            self::assertSame($root, $allowed->assignmentId);
        }
        self::assertRoute($this->reads->decision(fn () => $decide->decide(
            $this->fixture->query($childB, context: 'home', actor: $adultA),
        ), searchesCoverage: false), ['unresolved', 'authority_unavailable']);

        $this->fixture->historicalCheckedAt = $position->recordedAt;
        $historical = $this->reads->decision(fn () => $explain->explain(
            $this->fixture->query($childA1, knownEpoch: $position->policyEpoch, context: 'home', actor: $adultA, viewer: $adultB),
        ), searchesCoverage: true);
        self::assertRoute($historical, ['allow', 'delegated', 'home-A1', 'home-A']);
        self::assertSame($before->termId, $historical->termId);
        self::assertSame($before->assignmentRevisionId, $historical->assignmentRevisionId);
        self::assertSame($before->metadata['terms_digest'], $historical->metadata['terms_digest']);
        self::assertSame($before->termId, $historical->metadata['coverage_candidates'][0]['candidate']->ruleRef);
        self::assertNotEmpty($historical->verifiedEvidences);
        $revoked = $this->reads->decision(fn () => $explain->explain(
            $this->fixture->query($childA1, knownEpoch: $position->policyEpoch, context: 'home', actor: $adultA, viewer: $adultA),
        ), searchesCoverage: false);
        self::assertRoute($revoked, ['deny', 'authority_revoked']);
        self::assertEquals(new CoverageDecision(DecisionOutcome::Deny, DecisionReason::AuthorityRevoked), $revoked);
    }

    public function test_s5_missing_context_is_unresolved_at_every_assignment_cardinality(): void
    {
        $this->fixture = new SponsorshipApplication($this->app, requiresContext: true);
        $adult = new Ref('test', 'adult', 'A');
        $this->fixture->grantAccess($adult, $this->student, DecideAccess::ACTION);
        $v1 = $this->database->table('trf_plan_versions')->where('space_id', $this->fixture->space->externalId)->value('id');
        $v2 = $this->fixture->publishDefinition((string) Str::uuid(), 2, requiresContext: true);
        $decide = $this->app->make(DecideAccess::class);
        $explain = $this->app->make(ExplainAccess::class);
        $missing = $this->fixture->query($this->student, context: null, actor: $adult);
        $expected = [];

        foreach ([0 => null, 1 => 'home', 2 => 'school'] as $count => $context) {
            if ($context !== null) {
                $version = $context === 'home' ? $v1 : $v2;
                $assignment = $this->fixture->assignment($this->student, FundingMode::Direct,
                    new Ref('test', 'basis', "direct-$context"), $this->student, context: $context, version: $version);
                $expected[$context] = [$assignment, $version];
            }
            self::assertSame($count, $this->database->table('trf_assignments')->where('space_id', $this->fixture->space->externalId)->count());
            $decision = $this->reads->decision(fn () => $decide->decide($missing), searchesCoverage: false);
            self::assertRoute($decision, ['unresolved', 'context_required']);
            self::assertEquals(new CoverageDecision(DecisionOutcome::Unresolved, DecisionReason::ContextRequired,
                policyEpoch: $decision->policyEpoch), $decision);
        }
        foreach ($expected as $context => [$assignment, $version]) {
            $query = $this->fixture->query($this->student, context: $context, actor: $adult);
            $decided = $this->reads->decision(fn () => $decide->decide($query));
            $explicit = $this->reads->decision(fn () => $explain->explain($query));
            $basis = "direct-$context";
            self::assertRoute($explicit, ['allow', 'allowed', 'direct', $basis, $basis, $this->student->externalId]);
            self::assertRoute($decided, ['allow', 'allowed', 'direct', $basis, $basis, $this->student->externalId]);
            self::assertSame($assignment, $explicit->assignmentId);
            self::assertSame($version, $explicit->planVersionId);
            self::assertSame($version, $explicit->originVersionId);
            $term = $this->database->table('trf_plan_terms')->where('space_id', $this->fixture->space->externalId)
                ->where('version_id', $version)->where('feature_key', SponsorshipApplication::FEATURE)->value('id');
            self::assertSame($term, $explicit->termId);
            self::assertSame($version, $decided->planVersionId);
            self::assertSame($term, $decided->termId);
            self::assertSame('selected', $explicit->metadata['coverage_candidates'][0]['disposition']);
            self::assertSame($term, $explicit->metadata['coverage_candidates'][0]['candidate']->ruleRef);
        }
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

    public function test_mixed_funding_explains_candidates_only_to_an_authorized_viewer(): void
    {
        $root = $this->fixture->assignment($this->sponsor);
        $budget = new Ref('test', 'basis', 'sponsor-budget');
        $contract = new Ref('test', 'basis', 'school-contract');
        $schoolA = new Ref('test', 'school', 'A');
        $this->save('school-A', $this->edge($root, $this->sponsor, $schoolA, 'school-A', included: $budget));
        $this->save('mixed', $this->edge($root, $this->sponsor, $this->school, 'mixed', included: $budget, overage: $contract, payer: $this->school));
        $this->save('general', new CoverageEdge($root, $this->sponsor, $this->school, $this->fixture->grantRelationship('general'), priority: -100));

        $query = $this->fixture->query($this->school);
        $decideAccess = $this->app->make(DecideAccess::class);
        $decide = $this->reads->decision(fn () => $decideAccess->decide($query), searchesCoverage: true);
        self::assertSame(DecisionOutcome::Allow, $decide->outcome);
        self::assertSame(DecisionReason::Delegated, $decide->reason);
        self::assertSame($root, $decide->assignmentId);
        self::assertEquals($budget, $decide->includedFunding);
        self::assertEquals($contract, $decide->overageFunding);
        self::assertEquals($this->school, $decide->payerRef);
        self::assertArrayNotHasKey('coverage_candidates', $decide->metadata);

        $explain = $this->app->make(ExplainAccess::class);
        $visible = $this->reads->decision(fn () => $explain->explain($query), searchesCoverage: true);
        $this->assertDecisionExample('mixed', $visible);

        $family = new Ref('test', 'family', 'B');
        $this->fixture->grantAccess($family, $this->school, ExplainAccess::ACTION);
        $familyView = $this->reads->decision(fn () => $explain->explain(
            $this->fixture->query($this->school, viewer: $family),
        ), searchesCoverage: true);
        self::assertEquals(new CoverageDecision(DecisionOutcome::Allow, DecisionReason::Delegated), $familyView);

        $this->fixture->grantAccess($schoolA, $schoolA, ExplainAccess::ACTION);
        $neighborView = $this->reads->decision(fn () => $explain->explain(
            $this->fixture->query($this->school, viewer: $schoolA),
        ), searchesCoverage: false);
        self::assertEquals(new CoverageDecision(DecisionOutcome::Unresolved, DecisionReason::AuthorityUnavailable), $neighborView);

        $this->fixture->denyActions = [ExplainAccess::FUNDING, ExplainAccess::EVIDENCE];
        $redacted = $this->reads->decision(fn () => $explain->explain($query), searchesCoverage: true);
        self::assertRoute($redacted, ['allow', 'delegated']);
        self::assertSame($visible->termId, $redacted->termId);
        self::assertNull($redacted->fundingMode);
        self::assertSame([], $redacted->verifiedEvidences);
        self::assertSame(['terms_digest'], array_keys($redacted->metadata));

        $schoolAResult = $this->reads->decision(fn () => $decideAccess->decide($this->fixture->query($schoolA)), searchesCoverage: true);
        self::assertRoute($schoolAResult, ['allow', 'delegated', 'school-A', 'sponsor-budget']);
        self::assertSame($decide->assignmentId, $schoolAResult->assignmentId);
        self::assertEquals($decide->includedFunding, $schoolAResult->includedFunding);

        $this->save('mixed', $this->edge($root, $this->sponsor, $this->school, 'mixed', included: $budget), 1);
        $withoutConsent = $this->reads->decision(fn () => $decideAccess->decide($query), searchesCoverage: true);
        self::assertRoute($withoutConsent, ['allow', 'delegated', 'mixed', 'sponsor-budget']);
        self::assertSame($decide->termId, $withoutConsent->termId);
    }

    public function test_s4_school_self_pay_short_circuits_a_higher_priority_sponsor(): void
    {
        $root = $this->fixture->assignment($this->sponsor);
        $budget = new Ref('test', 'basis', 'sponsor-budget');
        $this->save('sponsor', $this->edge($root, $this->sponsor, $this->school, 'sponsor', priority: -100, included: $budget));
        $query = $this->fixture->query($this->school);
        $decide = $this->app->make(DecideAccess::class);
        self::assertRoute($this->reads->decision(fn () => $decide->decide($query), searchesCoverage: true),
            ['allow', 'delegated', 'sponsor', 'sponsor-budget']);

        $ownBasis = new Ref('test', 'basis', 'private-B-contract');
        $ownPayer = new Ref('test', 'payer', 'private-B');
        $assignment = $this->fixture->assignment($this->school, FundingMode::SelfPay, $ownBasis, $ownPayer,
            context: SponsorshipApplication::CONTEXT, priority: 100);
        $selfPay = $this->reads->decision(fn () => $decide->decide($query), searchesCoverage: false);
        self::assertRoute($selfPay, ['allow', 'self_pay', 'direct', 'private-B-contract', 'private-B-contract', 'private-B']);
        self::assertSame(FundingMode::SelfPay, $selfPay->fundingMode);
        self::assertSame($assignment, $selfPay->assignmentId);
    }

    public function test_closest_path_wins_and_self_pay_and_local_block_take_precedence(): void
    {
        $root = $this->fixture->assignment($this->sponsor);
        $this->save('sponsor', $this->edge($root, $this->sponsor, $this->school, 'sponsor', delegable: true));
        $this->save('student-via-school', $this->edge($root, $this->school, $this->student, 'via-school', priority: -100));
        $this->save('student-direct', $this->edge($root, $this->sponsor, $this->student, 'direct', priority: 100));
        $query = $this->fixture->query($this->student);
        $decide = $this->app->make(DecideAccess::class);
        self::assertSame('student-direct', $decide->decide($query)->coverageSelector);

        $selfPay = $this->fixture->assignment($this->student, FundingMode::SelfPay, new Ref('test', 'basis', 'family'), $this->student);
        $this->fixture->relations = [];
        $decision = $decide->decide($query);
        self::assertSame(DecisionReason::SelfPay, $decision->reason);
        self::assertSame($selfPay, $decision->assignmentId);

        $context = SponsorshipApplication::CONTEXT;
        $start = new DateTimeImmutable(SponsorshipApplication::START);
        $feature = $this->fixture->featureId;
        $authority = $this->fixture->relationship('sponsor')->authority;
        $evidence = new Ref('test', 'evidence', 'subject-block');
        $input = SetOverride::input($this->school, $feature, OverrideAction::LocalBlock, $start, null, $authority, $evidence, $context);
        $blocked = $this->app->make(SetOverride::class)->override(
            $this->fixture->space->externalId, 'block', $this->school, $feature, OverrideAction::LocalBlock, $start, null, 0, 'block',
            $this->fixture->proof(SetOverride::ACTION, 'block', 'block', 0, $input), $authority, $evidence, $context,
        );
        self::assertNull($blocked->rejection);
        $schoolQuery = $this->fixture->query($this->school);
        self::assertRoute($this->reads->decision(fn () => $decide->decide($schoolQuery), searchesCoverage: false), ['deny', 'local_block']);

        $other = new Ref('test', 'sponsor', 'M2');
        $otherRoot = $this->fixture->assignment($other);
        $this->save('sponsor', $this->edge($otherRoot, $other, $this->school, 'sponsor-2'), 1);
        self::assertRoute($this->reads->decision(fn () => $decide->decide($schoolQuery), searchesCoverage: false), ['deny', 'local_block']);

        $schoolA = new Ref('test', 'school', 'A');
        $edge = $this->edge($otherRoot, $other, $schoolA, 'second-school');
        $position = $this->fixture->set('second-school', $edge);
        $this->fixture->requireResult($position);
        $schoolAQuery = $this->fixture->query($schoolA);
        $before = $this->reads->decision(fn () => $decide->decide($schoolAQuery), searchesCoverage: true);
        $correctedVersion = $this->fixture->publishDefinition((string) Str::uuid(), 2, requiresContext: false);
        $corrected = $this->fixture->assignment(
            $other, version: $correctedVersion, from: new DateTimeImmutable('2026-10-03T00:00:00Z'),
            until: new DateTimeImmutable('2026-10-07T00:00:00Z'), revision: 1,
        );
        self::assertSame($otherRoot, $corrected);
        $after = $this->reads->decision(fn () => $decide->decide($schoolAQuery), searchesCoverage: true);
        self::assertRoute($after, ['allow', 'delegated', 'second-school']);
        self::assertSame($otherRoot, $after->assignmentId);
        self::assertSame($correctedVersion, $after->planVersionId);
        self::assertNotSame($before->assignmentRevisionId, $after->assignmentRevisionId);
        foreach (['2026-10-02T23:59:59Z', '2026-10-07T00:00:00Z'] as $at) {
            $outside = $this->reads->decision(fn () => $decide->decide($this->fixture->query($schoolA, $at)), searchesCoverage: true);
            self::assertSame($before->planVersionId, $outside->planVersionId);
        }
        $this->fixture->historicalCheckedAt = $position->recordedAt;
        $historical = $this->reads->decision(fn () => $this->app->make(ExplainAccess::class)->explain(
            $this->fixture->query($schoolA, knownEpoch: $position->policyEpoch),
        ), searchesCoverage: true);
        self::assertRoute($historical, ['allow', 'delegated', 'second-school']);
        self::assertSame($before->planVersionId, $historical->planVersionId);
        self::assertSame($before->assignmentRevisionId, $historical->assignmentRevisionId);
        self::assertSame([$otherRoot, $otherRoot], $this->database->table('trf_coverages')
            ->where('space_id', $this->fixture->space->externalId)->whereIn('coverage_key', ['sponsor', 'second-school'])
            ->whereRaw('upper_inf(known)')->pluck('sponsor_assignment_id')->all());
        self::assertRoute($this->reads->decision(fn () => $decide->decide($schoolQuery), searchesCoverage: false), ['deny', 'local_block']);
    }

    public function test_coverage_fk_rejects_a_sponsor_assignment_from_another_space(): void
    {
        $root = $this->fixture->assignment($this->sponsor);
        $this->save('school-B', $this->edge($root, $this->sponsor, $this->school, 'school-B'));
        $edge = $this->database->table('trf_coverages')->where('space_id', $this->fixture->space->externalId)
            ->where('coverage_key', 'school-B');
        self::assertSame($root, $edge->value('sponsor_assignment_id'));
        $local = $this->reads->decision(fn () => $this->app->make(DecideAccess::class)->decide($this->fixture->query($this->school)),
            searchesCoverage: true);
        self::assertSame($root, $local->assignmentId);

        $foreign = new SponsorshipApplication($this->app);
        $foreignRoot = $foreign->assignment($this->sponsor);
        self::assertNotSame($this->fixture->space->externalId, $foreign->space->externalId);
        self::assertRoute($this->reads->decision(fn () => $this->app->make(DecideAccess::class)->decide($foreign->query($this->school)),
            searchesCoverage: true), ['deny', 'no_rule']);
        try {
            (clone $edge)->update(['sponsor_assignment_id' => $foreignRoot]);
            self::fail('The coverage FK accepted a sponsor assignment from another space.');
        } catch (QueryException $exception) {
            self::assertSame('23503', $exception->getCode());
        }
        self::assertSame($root, $edge->value('sponsor_assignment_id'));
    }

    public function test_equal_rank_coalesces_only_equivalent_funding_and_explains_a_tie(): void
    {
        $root = $this->fixture->assignment($this->sponsor);
        $budget = new Ref('test', 'basis', 'sponsor-budget');
        $overage = new Ref('test', 'basis', 'school-contract');
        $this->save('a', $this->edge($root, $this->sponsor, $this->school, 'a', included: $budget, overage: $overage, payer: $this->school));
        $this->save('b', $this->edge($root, $this->sponsor, $this->school, 'b', included: $budget, overage: $overage, payer: $this->school));
        $this->save('c', $this->edge($root, $this->sponsor, $this->school, 'c', priority: 1));
        $query = $this->fixture->query($this->school);
        $explain = $this->app->make(ExplainAccess::class);
        $equivalent = $explain->explain($query);
        self::assertSame(DecisionReason::Delegated, $equivalent->reason);
        self::assertSame(['selected', 'equivalent', 'lower_rank'], array_column($equivalent->metadata['coverage_candidates'], 'disposition'));
        self::assertSame(['a', 'b'], array_map(
            static fn ($evidence): string => $evidence->subjectScopeRef->externalId, array_slice($equivalent->verifiedEvidences, -2),
        ));

        $otherBudget = new Ref('test', 'basis', 'other-budget');
        $this->save('b', $this->edge($root, $this->sponsor, $this->school, 'b', included: $otherBudget, overage: $overage, payer: $this->school), 1);
        self::assertSame(DecisionReason::AmbiguousCoverage, $explain->explain($query)->reason);

        $other = new Ref('test', 'sponsor', 'M2');
        $otherRoot = $this->fixture->assignment($other);
        $this->save('b', $this->edge($otherRoot, $other, $this->school, 'b', included: $budget, overage: $overage, payer: $other), 2);
        $tied = $this->reads->decision(fn () => $explain->explain($query), searchesCoverage: true);
        $this->assertDecisionExample('tie', $tied);
        self::assertRoute($this->reads->decision(fn () => $this->app->make(DecideAccess::class)->decide($query), searchesCoverage: true),
            ['unresolved', 'ambiguous_coverage']);
    }

    public function test_writes_reject_cycles_and_missing_delegation_and_reads_reject_broken_chains(): void
    {
        $root = $this->fixture->assignment($this->sponsor);
        $parent = $this->edge($root, $this->sponsor, $this->school, 'parent');
        $this->save('parent', $parent);
        $child = $this->edge($root, $this->school, $this->student, 'child');
        self::assertSame('delegation_unavailable', $this->fixture->set('child', $child)->rejection);
        $this->save('parent', $this->edge($root, $this->sponsor, $this->school, 'parent', delegable: true), 1);
        $this->fixture->requireResult($this->fixture->set('child', $child, attempt: '-after-grant'));
        $back = $this->edge($root, $this->student, $this->sponsor, 'back');
        self::assertSame('coverage_cycle', $this->fixture->set('cycle', $back)->rejection);
        self::assertSame('coverage_cycle', $this->fixture->set('self', $this->edge($root, $this->sponsor, $this->sponsor, 'self-loop'))->rejection);

        $decide = $this->app->make(DecideAccess::class);
        $query = $this->fixture->query($this->student);
        $decision = $decide->decide($query);
        self::assertSame(DecisionReason::Delegated, $decision->reason);
        self::assertSame(['parent', 'child'], array_column($decision->coveragePath, 'coverageKey'));
        self::assertEquals([$this->sponsor, $this->school], array_column($decision->coveragePath, 'fromRef'));
        self::assertEquals([$this->school, $this->student], array_column($decision->coveragePath, 'beneficiaryRef'));
        $evidence = $this->fixture->relations;
        $this->fixture->relations = ['child'];
        self::assertSame(DecisionReason::UnresolvedChain, $decide->decide($query)->reason);
        $this->fixture->relations = $evidence;

        $this->save('parent', $parent, 2);
        self::assertSame(DecisionReason::UnresolvedChain, $decide->decide($query)->reason);

        // An imported cyclic graph must fail closed even when all its edge proofs are present.
        $this->database->table('trf_coverages')->where('coverage_key', 'parent')->whereRaw('upper_inf(known)')
            ->update(['from_ref' => $this->student->key(), 'delegable' => true]);
        self::assertSame(DecisionReason::UnresolvedChain, $decide->decide($query)->reason);
    }

    public function test_retroactive_correction_replays_and_preserves_both_sides_and_previous_knowledge(): void
    {
        $root = $this->fixture->assignment($this->sponsor);
        $base = new Ref('test', 'basis', 'base');
        $replacement = new Ref('test', 'basis', 'replacement');
        $previous = $this->fixture->set('journal', $this->edge($root, $this->sponsor, $this->school, 'journal', included: $base));
        $this->fixture->requireResult($previous);
        $correction = $this->edge($root, $this->sponsor, $this->school, 'journal', included: $replacement);
        $period = new CoveragePeriod(new DateTimeImmutable('2026-10-03T00:00:00Z'), new DateTimeImmutable('2026-10-07T00:00:00Z'));
        $badProof = $this->fixture->proof(SetCoverage::ACTION, 'journal', 'invalid-payload', 1, []);
        self::assertSame('invalid_admin_proof', $this->app->make(SetCoverage::class)->setCoverage('journal', 1, $correction, $period, $badProof)->rejection);
        $revised = $this->fixture->set('journal', $correction, 1, $period);
        $this->fixture->requireResult($revised);
        self::assertEquals($revised, $this->fixture->set('journal', $correction, 1, $period));
        self::assertSame('stale_revision', $this->fixture->set('journal', $correction, 1, $period, '-stale')->rejection);
        $segments = $this->database->table('trf_coverages')->where('coverage_key', 'journal');
        self::assertSame(4, $segments->count());
        self::assertSame(3, (clone $segments)->whereRaw('upper_inf(known)')->count());
        self::assertSame($this->fixture->source->key(), Ref::fromKey(
            $this->database->table('trf_commands')->where('operation_key', 'set-journal-1')->value('source_ref'),
        )->key());

        $decide = $this->app->make(DecideAccess::class);
        foreach (['2026-10-02T23:59:59Z' => $base, '2026-10-03T00:00:00Z' => $replacement, '2026-10-07T00:00:00Z' => $base] as $at => $basis) {
            self::assertEquals($basis, $decide->decide($this->fixture->query($this->school, $at))->includedFunding);
        }
        $this->fixture->historicalCheckedAt = $previous->recordedAt;
        $historical = $this->app->make(ExplainAccess::class)->explain($this->fixture->query($this->school, knownEpoch: $previous->policyEpoch));
        self::assertEquals($base, $historical->includedFunding);
        self::assertEquals($historical, $this->app->make(ExplainAccess::class)->explain(
            $this->fixture->query($this->school, knownAt: $previous->recordedAt),
        ));
        self::assertNull($decide->decide($this->fixture->query($this->school, context: 'home'))->assignmentId);
        self::assertSame(DecisionReason::NoRule, $decide->decide($this->fixture->query($this->school, '2026-09-30T23:59:59Z'))->reason);
    }

    public function test_the_sponsored_term_keeps_its_context_requirement_after_a_new_definition(): void
    {
        $this->fixture = new SponsorshipApplication($this->app, requiresContext: true);
        $root = $this->fixture->assignment($this->sponsor);
        $this->save('journal', new CoverageEdge($root, $this->sponsor, $this->school, $this->fixture->grantRelationship('journal')));
        $this->fixture->publishDefinition((string) Str::uuid(), 2, requiresContext: false);

        $decide = $this->app->make(DecideAccess::class);
        self::assertSame(DecisionReason::ContextRequired, $decide->decide($this->fixture->query($this->school, context: null))->reason);
        self::assertSame(DecisionReason::Delegated, $decide->decide($this->fixture->query($this->school))->reason);
    }

    public function test_space_fence_is_acquired_before_journaling(): void
    {
        $root = $this->fixture->assignment($this->sponsor);
        $edge = $this->edge($root, $this->sponsor, $this->school, 'journal');
        Config::set('tariffler.lock_timeout_ms', 30);
        Config::set('tariffler.retry.max_attempts', 1);

        $this->primary->transaction(function () use ($edge): void {
            $this->primary->table('trf_spaces')->where('id', $this->fixture->space->externalId)->lock('for key share')->first();
            self::assertSame('busy', $this->fixture->set('journal', $edge)->rejection);
            self::assertFalse($this->database->table('trf_commands')->where('operation_key', 'set-journal-0')->exists());
        });
        $this->fixture->requireResult($this->fixture->set('journal', $edge));
    }

    private function edge(
        string $assignment, Ref $from, Ref $to, string $relationship, bool $delegable = false,
        int $priority = 0, ?Ref $included = null, ?Ref $overage = null, ?Ref $payer = null,
    ): CoverageEdge {
        return new CoverageEdge(
            $assignment, $from, $to, $this->fixture->grantRelationship($relationship),
            SponsorshipApplication::CONTEXT, SponsorshipApplication::FEATURE, $priority, $delegable, $included, $overage, $payer,
        );
    }

    private function save(string $key, CoverageEdge $edge, int $revision = 0): void
    {
        self::assertNull($this->fixture->set($key, $edge, $revision)->rejection);
    }

    private function assertDecisionExample(string $name, CoverageDecision $decision): void
    {
        $examples = json_decode(file_get_contents(__DIR__.'/expected-decisions.json'), true, flags: JSON_THROW_ON_ERROR);
        $candidates = [];
        foreach ($decision->metadata['coverage_candidates'] as ['candidate' => $candidate, 'disposition' => $disposition]) {
            $candidates[] = [
                'selector' => $candidate->coverageSelector,
                'rank' => [$candidate->pathLength, $candidate->specificity, $candidate->priority],
                'payer' => $candidate->payerRef?->externalId,
                'relationship' => $candidate->evidences[0]->subjectScopeRef->externalId,
                'disposition' => $disposition,
            ];
        }
        self::assertSame($examples[$name], [
            'outcome' => $decision->outcome->value,
            'reason' => $decision->reason->value,
            'selector' => $decision->coverageSelector,
            'included' => $decision->includedFunding?->externalId,
            'overage' => $decision->overageFunding?->externalId,
            'payer' => $decision->payerRef?->externalId,
            'candidates' => $candidates,
        ]);
    }

    /** @param list<string|null> $expected Outcome, reason, selector, included basis, overage basis, payer. */
    private static function assertRoute(CoverageDecision $decision, array $expected): void
    {
        self::assertSame(array_pad($expected, 6, null), [
            $decision->outcome->value,
            $decision->reason->value,
            $decision->coverageSelector,
            $decision->includedFunding?->externalId,
            $decision->overageFunding?->externalId,
            $decision->payerRef?->externalId,
        ]);
    }
}
