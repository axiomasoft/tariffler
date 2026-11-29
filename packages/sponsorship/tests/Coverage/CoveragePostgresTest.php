<?php

declare(strict_types=1);

namespace Tariffler\Sponsorship\Tests\Coverage;

use DateTimeImmutable;
use Illuminate\Database\PostgresConnection;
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
use Tariffler\Tests\Consumer\SponsorshipApplication;

require_once dirname(__DIR__, 4).'/tests/Consumer/SponsorshipApplication.php';

final class CoveragePostgresTest extends TestCase
{
    private PostgresConnection $database;

    private PostgresConnection $primary;

    private string $schema;

    private SponsorshipApplication $fixture;

    private Ref $ministry;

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
        self::assertSame(0, Artisan::call('migrate', ['--database' => 'pgsql::direct', '--force' => true]), Artisan::output());
        $this->fixture = new SponsorshipApplication($this->app);
        $this->ministry = new Ref('test', 'ministry', 'M1');
        $this->school = new Ref('test', 'school', 'B');
        $this->student = new Ref('test', 'student', 'studying');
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
        $root = $this->fixture->assignment($this->ministry);
        $budget = new Ref('test', 'basis', 'ministry-budget');
        $contract = new Ref('test', 'basis', 'school-contract');
        $this->save('mixed', $this->edge($root, $this->ministry, $this->school, 'mixed', included: $budget, overage: $contract, payer: $this->school));
        $this->save('general', new CoverageEdge($root, $this->ministry, $this->school, $this->fixture->grantRelationship('general'), priority: -100));

        $query = $this->fixture->query($this->school);
        $decide = $this->app->make(DecideAccess::class)->decide($query);
        self::assertSame(DecisionOutcome::Allow, $decide->outcome);
        self::assertSame(DecisionReason::Delegated, $decide->reason);
        self::assertSame($root, $decide->assignmentId);
        self::assertEquals($budget, $decide->includedFunding);
        self::assertEquals($contract, $decide->overageFunding);
        self::assertEquals($this->school, $decide->payerRef);
        self::assertArrayNotHasKey('coverage_candidates', $decide->metadata);

        $explain = $this->app->make(ExplainAccess::class);
        $visible = $explain->explain($query);
        $this->assertDecisionExample('mixed', $visible);

        $this->fixture->denyActions = [ExplainAccess::FUNDING, ExplainAccess::EVIDENCE];
        $redacted = $explain->explain($query);
        self::assertSame(DecisionReason::Delegated, $redacted->reason);
        self::assertNull($redacted->payerRef);
        self::assertSame([], $redacted->verifiedEvidences);
        self::assertArrayNotHasKey('coverage_candidates', $redacted->metadata);
    }

    public function test_closest_path_wins_and_self_pay_and_local_block_take_precedence(): void
    {
        $root = $this->fixture->assignment($this->ministry);
        $this->save('ministry', $this->edge($root, $this->ministry, $this->school, 'ministry', delegable: true));
        $this->save('student-via-school', $this->edge($root, $this->school, $this->student, 'via-school', priority: -100));
        $this->save('student-direct', $this->edge($root, $this->ministry, $this->student, 'direct', priority: 100));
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
        $authority = $this->fixture->relationship('ministry')->authority;
        $evidence = new Ref('test', 'evidence', 'subject-block');
        $input = SetOverride::input($this->school, $feature, OverrideAction::LocalBlock, $start, null, $authority, $evidence, $context);
        $blocked = $this->app->make(SetOverride::class)->override(
            $this->fixture->space->externalId, 'block', $this->school, $feature, OverrideAction::LocalBlock, $start, null, 0, 'block',
            $this->fixture->proof(SetOverride::ACTION, 'block', 'block', 0, $input), $authority, $evidence, $context,
        );
        self::assertNull($blocked->rejection);
        $schoolQuery = $this->fixture->query($this->school);
        self::assertSame(DecisionReason::LocalBlock, $decide->decide($schoolQuery)->reason);

        $other = new Ref('test', 'ministry', 'M2');
        $otherRoot = $this->fixture->assignment($other);
        $this->save('ministry', $this->edge($otherRoot, $other, $this->school, 'ministry-2'), 1);
        self::assertSame(DecisionReason::LocalBlock, $decide->decide($schoolQuery)->reason);
    }

    public function test_equal_rank_coalesces_only_equivalent_funding_and_explains_a_tie(): void
    {
        $root = $this->fixture->assignment($this->ministry);
        $budget = new Ref('test', 'basis', 'ministry-budget');
        $overage = new Ref('test', 'basis', 'school-contract');
        $this->save('a', $this->edge($root, $this->ministry, $this->school, 'a', included: $budget, overage: $overage, payer: $this->school));
        $this->save('b', $this->edge($root, $this->ministry, $this->school, 'b', included: $budget, overage: $overage, payer: $this->school));
        $this->save('c', $this->edge($root, $this->ministry, $this->school, 'c', priority: 1));
        $query = $this->fixture->query($this->school);
        $explain = $this->app->make(ExplainAccess::class);
        $equivalent = $explain->explain($query);
        self::assertSame(DecisionReason::Delegated, $equivalent->reason);
        self::assertSame(['selected', 'equivalent', 'lower_rank'], array_column($equivalent->metadata['coverage_candidates'], 'disposition'));
        self::assertSame(['a', 'b'], array_map(
            static fn ($evidence): string => $evidence->subjectScopeRef->externalId, array_slice($equivalent->verifiedEvidences, -2),
        ));

        $otherBudget = new Ref('test', 'basis', 'other-budget');
        $this->save('b', $this->edge($root, $this->ministry, $this->school, 'b', included: $otherBudget, overage: $overage, payer: $this->school), 1);
        self::assertSame(DecisionReason::AmbiguousCoverage, $explain->explain($query)->reason);

        $other = new Ref('test', 'ministry', 'M2');
        $otherRoot = $this->fixture->assignment($other);
        $this->save('b', $this->edge($otherRoot, $other, $this->school, 'b', included: $budget, overage: $overage, payer: $other), 2);
        $tied = $explain->explain($query);
        $this->assertDecisionExample('tie', $tied);
    }

    public function test_writes_reject_cycles_and_missing_delegation_and_reads_reject_broken_chains(): void
    {
        $root = $this->fixture->assignment($this->ministry);
        $parent = $this->edge($root, $this->ministry, $this->school, 'parent');
        $this->save('parent', $parent);
        $child = $this->edge($root, $this->school, $this->student, 'child');
        self::assertSame('delegation_unavailable', $this->fixture->set('child', $child)->rejection);
        $this->save('parent', $this->edge($root, $this->ministry, $this->school, 'parent', delegable: true), 1);
        $this->fixture->requireResult($this->fixture->set('child', $child, attempt: '-after-grant'));
        $back = $this->edge($root, $this->student, $this->ministry, 'back');
        self::assertSame('coverage_cycle', $this->fixture->set('cycle', $back)->rejection);
        self::assertSame('coverage_cycle', $this->fixture->set('self', $this->edge($root, $this->ministry, $this->ministry, 'self-loop'))->rejection);

        $decide = $this->app->make(DecideAccess::class);
        $query = $this->fixture->query($this->student);
        self::assertSame(DecisionReason::Delegated, $decide->decide($query)->reason);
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
        $root = $this->fixture->assignment($this->ministry);
        $base = new Ref('test', 'basis', 'base');
        $replacement = new Ref('test', 'basis', 'replacement');
        $previous = $this->fixture->set('journal', $this->edge($root, $this->ministry, $this->school, 'journal', included: $base));
        $this->fixture->requireResult($previous);
        $correction = $this->edge($root, $this->ministry, $this->school, 'journal', included: $replacement);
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
        $root = $this->fixture->assignment($this->ministry);
        $this->save('journal', new CoverageEdge($root, $this->ministry, $this->school, $this->fixture->grantRelationship('journal')));
        $this->fixture->publishDefinition((string) Str::uuid(), 2, requiresContext: false);

        $decide = $this->app->make(DecideAccess::class);
        self::assertSame(DecisionReason::ContextRequired, $decide->decide($this->fixture->query($this->school, context: null))->reason);
        self::assertSame(DecisionReason::Delegated, $decide->decide($this->fixture->query($this->school))->reason);
    }

    public function test_space_fence_is_acquired_before_journaling(): void
    {
        $root = $this->fixture->assignment($this->ministry);
        $edge = $this->edge($root, $this->ministry, $this->school, 'journal');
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
}
