<?php

declare(strict_types=1);

namespace Tariffler\Sponsorship\Tests\Coverage;

use DateTimeImmutable;
use Illuminate\Database\PostgresConnection;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Facade;
use Orchestra\Testbench\TestCase;
use Packman\Plugins\Contracts\Contributions\Extensions;
use Packman\Plugins\Laravel\PluginsServiceProvider;
use Tariffler\Core\Access\ApplyAuthorityChange;
use Tariffler\Core\Access\DecideAccess;
use Tariffler\Core\Catalog\SetOverride;
use Tariffler\Core\Contracts\AuthorityVerifier;
use Tariffler\Core\Contracts\CoverageContributor;
use Tariffler\Core\Data\AccessQuery;
use Tariffler\Core\Data\AuthorityEvidence;
use Tariffler\Core\Data\AuthorityProof;
use Tariffler\Core\Data\CoverageDecision;
use Tariffler\Core\Data\Ref;
use Tariffler\Core\Database\CentralConnection;
use Tariffler\Core\Enums\AuthorityHeadKind;
use Tariffler\Core\Enums\CommandResultCode;
use Tariffler\Core\Enums\EvidenceOutcome;
use Tariffler\Core\Enums\FundingMode;
use Tariffler\Core\Enums\OverrideAction;
use Tariffler\Core\TarifflerServiceProvider;
use Tariffler\Sponsorship\Coverage\CoverageEdge;
use Tariffler\Sponsorship\Coverage\CoverageRelationship;
use Tariffler\Sponsorship\SponsorshipServiceProvider;
use Tariffler\Tests\Access\AccessReadProbe;
use Tariffler\Tests\Consumer\SponsorshipApplication;

require_once dirname(__DIR__, 4).'/tests/Consumer/SponsorshipApplication.php';
require_once dirname(__DIR__, 3).'/core/tests/Access/Fixtures/AccessReadProbe.php';

/**
 * P09 verification: delegated coverage boundaries, E2.2 revocation/stream gap,
 * E2.3 SelfPay/local veto, and core-only rollback without Sponsorship.
 */
final class DelegatedCoverageLimitPostgresTest extends TestCase
{
    private PostgresConnection $database;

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
        $this->schema = 'trf_p09_'.bin2hex(random_bytes(8));
        $this->database->statement('CREATE EXTENSION IF NOT EXISTS btree_gist WITH SCHEMA public');
        $this->database->statement("CREATE SCHEMA {$this->schema}");
        foreach ([$this->database, CentralConnection::database(direct: true)] as $connection) {
            $connection->setTablePrefix('p09_');
            $connection->selectOne("SELECT set_config('search_path', ?, false)", [$this->schema], false);
        }
        $this->app->make('migrator')->path(dirname(__DIR__, 3).'/core/database/migrations');
        $this->app->make('migrator')->path(dirname(__DIR__, 2).'/database/migrations');
        self::assertSame(0, Artisan::call('migrate', ['--database' => 'pgsql::direct', '--force' => true]), Artisan::output());
        $this->reads = new AccessReadProbe($this->database->getTablePrefix());
        $this->fixture = new SponsorshipApplication($this->app);
        $this->sponsor = new Ref('test', 'sponsor', 'M1');
        $this->school = new Ref('test', 'school', 'B');
        $this->student = new Ref('test', 'student', 'C');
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

    public function test_j5_delegation_chain_preserves_overage_payer_and_fails_closed_on_missing_or_revoked_parent(): void
    {
        $root = $this->fixture->assignment($this->sponsor);
        $budget = new Ref('test', 'basis', 'ministry-budget');
        $parentOverage = new Ref('test', 'basis', 'school-parent-contract');
        $childOverage = new Ref('test', 'basis', 'student-overage-contract');

        $parent = new CoverageEdge(
            $root, $this->sponsor, $this->school, $this->fixture->grantRelationship('parent-edge'),
            SponsorshipApplication::CONTEXT, SponsorshipApplication::FEATURE,
            priority: 0, delegable: true, includedBasis: $budget, overageBasis: $parentOverage, payer: $this->school,
        );
        $child = new CoverageEdge(
            $root, $this->school, $this->student, $this->fixture->grantRelationship('child-edge'),
            SponsorshipApplication::CONTEXT, SponsorshipApplication::FEATURE,
            priority: 0, delegable: false, includedBasis: $budget, overageBasis: $childOverage, payer: $this->school,
        );
        $this->fixture->requireResult($this->fixture->set('parent-edge', $parent));
        $this->fixture->requireResult($this->fixture->set('child-edge', $child));

        $decide = $this->app->make(DecideAccess::class);
        $query = $this->fixture->query($this->student);
        $allowed = $this->reads->decision(fn () => $decide->decide($query), searchesCoverage: true);
        self::assertRoute($allowed, ['allow', 'delegated', 'child-edge', 'ministry-budget', 'student-overage-contract', 'B']);
        self::assertSame(['parent-edge', 'child-edge'], array_column($allowed->coveragePath, 'coverageKey'));

        // Beyond delegation limit: child edge has delegable=false so a 3rd hop is rejected at write time.
        $subStudent = new Ref('test', 'student', 'D');
        $tooDeep = new CoverageEdge(
            $root, $this->student, $subStudent, $this->fixture->grantRelationship('too-deep'),
            SponsorshipApplication::CONTEXT, SponsorshipApplication::FEATURE,
            includedBasis: $budget, overageBasis: $childOverage, payer: $this->school,
        );
        self::assertSame('delegation_unavailable', $this->fixture->set('too-deep', $tooDeep)->rejection);
        self::assertRoute(
            $this->reads->decision(fn () => $decide->decide($this->fixture->query($subStudent)), searchesCoverage: true),
            ['deny', 'no_rule'],
        );

        // Omitting parent edge proof (missing basis / dropped E2.2 event) must NOT widen access or change payer.
        $fullRelations = $this->fixture->relations;
        $this->fixture->relations = ['child-edge', 'too-deep'];
        $missingProof = $this->reads->decision(fn () => $decide->decide($query), searchesCoverage: true);
        self::assertRoute($missingProof, ['unresolved', 'unresolved_chain']);
        self::assertNull($missingProof->payerRef);
        self::assertNull($missingProof->overageFunding);
        $this->fixture->relations = $fullRelations;

        // Revoking the parent edge's authority subject permanently blocks the chain.
        $parentRel = $this->fixture->relationship('parent-edge');
        $this->applyAuthority($parentRel->authority, $parentRel->stream, AuthorityHeadKind::Subject, $parentRel->subject, 2, 2, blocked: true);
        $revoked = $this->reads->decision(fn () => $decide->decide($query), searchesCoverage: false);
        self::assertRoute($revoked, ['deny', 'authority_revoked']);
        self::assertNull($revoked->payerRef);
        self::assertNull($revoked->overageFunding);
    }

    public function test_e2_2_stream_gap_isolates_affected_school_and_recovers_after_replay(): void
    {
        $root = $this->fixture->assignment($this->sponsor);
        $schoolA = new Ref('test', 'school', 'A');
        $schoolB = new Ref('test', 'school', 'B');
        $budget = new Ref('test', 'basis', 'ministry-budget');
        $overageA = new Ref('test', 'basis', 'school-a-overage');
        $overageB = new Ref('test', 'basis', 'school-b-overage');

        $authority = new Ref('test', 'authority', 'edufy-stream');
        $streamA = new Ref('test', 'stream', 'school-A');
        $streamB = new Ref('test', 'stream', 'school-B');
        $subjectA = new Ref('test', 'relationship', 'edge-A');
        $subjectB = new Ref('test', 'relationship', 'edge-B');

        $this->applyAuthority($authority, $streamA, AuthorityHeadKind::Stream, null, 10, 1, blocked: false, checkpoint: true);
        $this->applyAuthority($authority, $streamA, AuthorityHeadKind::Subject, $subjectA, 10, 1, blocked: false);
        $this->applyAuthority($authority, $streamB, AuthorityHeadKind::Stream, null, 20, 1, blocked: false, checkpoint: true);
        $this->applyAuthority($authority, $streamB, AuthorityHeadKind::Subject, $subjectB, 20, 1, blocked: false);

        $relA = new CoverageRelationship($authority, $streamA, $subjectA);
        $relB = new CoverageRelationship($authority, $streamB, $subjectB);
        $this->fixture->requireResult($this->fixture->set('edge-A', new CoverageEdge(
            $root, $this->sponsor, $schoolA, $relA, SponsorshipApplication::CONTEXT, SponsorshipApplication::FEATURE,
            includedBasis: $budget, overageBasis: $overageA, payer: $schoolA,
        )));
        $this->fixture->requireResult($this->fixture->set('edge-B', new CoverageEdge(
            $root, $this->sponsor, $schoolB, $relB, SponsorshipApplication::CONTEXT, SponsorshipApplication::FEATURE,
            includedBasis: $budget, overageBasis: $overageB, payer: $schoolB,
        )));

        $verifier = new class($this->fixture, $relA, $relB) implements AuthorityVerifier
        {
            public function __construct(
                private SponsorshipApplication $base,
                private CoverageRelationship $relA,
                private CoverageRelationship $relB,
            ) {}

            public function verify(AccessQuery $query, string $action, ?string $operationKey = null): AuthorityProof
            {
                $baseProof = $this->base->verify($query, $action, $operationKey);
                $checked = new DateTimeImmutable('-1 second');
                $extra = [];
                if ($query->beneficiary->key() === (new Ref('test', 'school', 'A'))->key()) {
                    $extra[] = new AuthorityEvidence($this->relA->authority, $this->relA->stream, $this->relA->subject, 1, 10, $checked, $checked->modify('+5 minutes'), $action, EvidenceOutcome::Allow);
                } elseif ($query->beneficiary->key() === (new Ref('test', 'school', 'B'))->key()) {
                    $extra[] = new AuthorityEvidence($this->relB->authority, $this->relB->stream, $this->relB->subject, 1, 20, $checked, $checked->modify('+5 minutes'), $action, EvidenceOutcome::Allow);
                }

                return new AuthorityProof($baseProof->action, $baseProof->actor, $baseProof->beneficiary, $baseProof->context, $baseProof->operationKey, [...$baseProof->evidences, ...$extra]);
            }
        };
        $this->app->instance(AuthorityVerifier::class, $verifier);
        $decide = $this->app->make(DecideAccess::class);

        self::assertRoute($decide->decide($this->fixture->query($schoolA)), ['allow', 'delegated', 'edge-A', 'ministry-budget', 'school-a-overage', 'A']);
        self::assertRoute($decide->decide($this->fixture->query($schoolB)), ['allow', 'delegated', 'edge-B', 'ministry-budget', 'school-b-overage', 'B']);

        // Out-of-order event A:12 before A:11 opens a stream gap ONLY on stream A.
        $this->applyAuthority($authority, $streamA, AuthorityHeadKind::Stream, null, 12, 1, blocked: false);
        $gapDecisionA = $decide->decide($this->fixture->query($schoolA));
        self::assertRoute($gapDecisionA, ['unresolved', 'authority_unavailable']);
        self::assertNull($gapDecisionA->payerRef);
        self::assertRoute($decide->decide($this->fixture->query($schoolB)), ['allow', 'delegated', 'edge-B', 'ministry-budget', 'school-b-overage', 'B']);

        // Replay A:11..12 with a distinct authorized operation key restores stream A without affecting stream B.
        $this->applyAuthority($authority, $streamA, AuthorityHeadKind::Stream, null, 11, 1, blocked: false, keySuffix: '-replay');
        $this->applyAuthority($authority, $streamA, AuthorityHeadKind::Stream, null, 12, 1, blocked: false, keySuffix: '-replay');
        self::assertRoute($decide->decide($this->fixture->query($schoolA)), ['allow', 'delegated', 'edge-A', 'ministry-budget', 'school-a-overage', 'A']);
        self::assertRoute($decide->decide($this->fixture->query($schoolB)), ['allow', 'delegated', 'edge-B', 'ministry-budget', 'school-b-overage', 'B']);
    }

    public function test_e2_3_self_pay_and_local_veto_prevent_sponsor_override(): void
    {
        $root = $this->fixture->assignment($this->sponsor);
        $budget = new Ref('test', 'basis', 'ministry-budget');
        $overage = new Ref('test', 'basis', 'school-overage');
        $this->fixture->requireResult($this->fixture->set('edge-B', new CoverageEdge(
            $root, $this->sponsor, $this->school, $this->fixture->grantRelationship('edge-B'),
            SponsorshipApplication::CONTEXT, SponsorshipApplication::FEATURE,
            priority: -100, includedBasis: $budget, overageBasis: $overage, payer: $this->school,
        )));
        $decide = $this->app->make(DecideAccess::class);
        $query = $this->fixture->query($this->school);

        self::assertRoute($this->reads->decision(fn () => $decide->decide($query), searchesCoverage: true), ['allow', 'delegated', 'edge-B', 'ministry-budget', 'school-overage', 'B']);

        $ownBasis = new Ref('test', 'basis', 'private-B-contract');
        $ownPayer = new Ref('test', 'payer', 'private-B');
        $this->fixture->assignment($this->school, FundingMode::SelfPay, $ownBasis, $ownPayer, context: SponsorshipApplication::CONTEXT, priority: 100);
        self::assertRoute(
            $this->reads->decision(fn () => $decide->decide($query), searchesCoverage: false),
            ['allow', 'self_pay', 'direct', 'private-B-contract', 'private-B-contract', 'private-B'],
        );

        $start = new DateTimeImmutable(SponsorshipApplication::START);
        $authority = $this->fixture->relationship('sponsor')->authority;
        $evidence = new Ref('test', 'evidence', 'subject-block');
        $input = SetOverride::input($this->school, $this->fixture->featureId, OverrideAction::LocalBlock, $start, null, $authority, $evidence, SponsorshipApplication::CONTEXT);
        $blocked = $this->app->make(SetOverride::class)->override(
            $this->fixture->space->externalId, 'p09-block', $this->school, $this->fixture->featureId, OverrideAction::LocalBlock,
            $start, null, 0, 'p09-block', $this->fixture->proof(SetOverride::ACTION, 'p09-block', 'p09-block', 0, $input),
            $authority, $evidence, SponsorshipApplication::CONTEXT,
        );
        self::assertNull($blocked->rejection);
        $denied = $this->reads->decision(fn () => $decide->decide($query), searchesCoverage: false);
        self::assertRoute($denied, ['deny', 'local_block']);
        self::assertNull($denied->payerRef);
        self::assertNull($denied->overageFunding);
    }

    public function test_rollback_core_only_without_sponsorship_keeps_direct_access_revocation_and_history(): void
    {
        $root = $this->fixture->assignment($this->sponsor);
        $directBasis = new Ref('test', 'basis', 'direct-school');
        $this->fixture->assignment($this->school, FundingMode::Direct, $directBasis, $this->school, context: SponsorshipApplication::CONTEXT);
        $rel = $this->fixture->grantRelationship('history-edge');
        $this->fixture->requireResult($this->fixture->set('history-edge', new CoverageEdge(
            $root, $this->sponsor, $this->student, $rel, SponsorshipApplication::CONTEXT, SponsorshipApplication::FEATURE,
        )));
        $this->applyAuthority($rel->authority, $rel->stream, AuthorityHeadKind::Subject, $rel->subject, 2, 2, blocked: true);

        $coverageCountBefore = $this->database->table('trf_coverages')
            ->where('space_id', $this->fixture->space->externalId)->count();
        self::assertSame(1, $coverageCountBefore);

        // Boot a separate core-only container WITHOUT SponsorshipServiceProvider on the same PG schema.
        $previousApp = $this->app;
        $coreApp = $this->createCoreOnlyApplication();
        try {
            $coreApp['config']->set('database.default', 'pgsql');
            $coreApp['config']->set('database.connections.pgsql', $previousApp['config']->get('database.connections.pgsql'));
            $coreApp['config']->set('database.connections.pgsql.prefix', 'p09_');
            $coreApp['config']->set('tariffler.connection', null);
            $coreApp->make('db')->connection('pgsql')->selectOne("SELECT set_config('search_path', ?, false)", [$this->schema], false);
            $coreApp->instance(AuthorityVerifier::class, $this->fixture);

            self::assertSame([], $coreApp->make(Extensions::class)->resolve(CoverageContributor::class));

            $coreDecide = $coreApp->make(DecideAccess::class);
            // Direct access on core-only verifier succeeds without loading Sponsorship or its edge proofs.
            $this->fixture->relations = [];
            $direct = $coreDecide->decide($this->fixture->query($this->school));
            self::assertRoute($direct, ['allow', 'allowed', 'direct', 'direct-school', 'direct-school', 'B']);

            // Revoked sponsorship relationship remains blocked even with Sponsorship unloaded.
            $this->fixture->relations = ['history-edge'];
            $revoked = $coreDecide->decide($this->fixture->query($this->student));
            self::assertRoute($revoked, ['deny', 'authority_revoked']);

            // Historical sponsorship edge stays preserved in storage.
            self::assertSame(
                $coverageCountBefore,
                $coreApp->make('db')->connection('pgsql')->table('trf_coverages')
                    ->where('space_id', $this->fixture->space->externalId)->count(),
            );
        } finally {
            Facade::setFacadeApplication($previousApp);
            $coreApp->flush();
        }
    }

    private function createCoreOnlyApplication(): Application
    {
        $helper = new class('core-only-helper') extends TestCase
        {
            protected function getPackageProviders($app): array
            {
                return [PluginsServiceProvider::class, TarifflerServiceProvider::class];
            }

            public function bootFreshCore(): Application
            {
                return $this->createApplication();
            }
        };

        return $helper->bootFreshCore();
    }

    private function applyAuthority(
        Ref $authority,
        Ref $stream,
        AuthorityHeadKind $kind,
        ?Ref $subject,
        int $sourceSeq,
        int $epoch,
        bool $blocked,
        bool $checkpoint = false,
        string $keySuffix = '',
    ): void {
        $resource = ApplyAuthorityChange::resource($authority, $stream, $subject);
        $key = 'p09-auth-'.hash('sha256', $resource)."-$sourceSeq-$epoch-".($checkpoint ? 'cp' : 'ev').$keySuffix;
        $input = ApplyAuthorityChange::input($authority, $stream, $kind, $subject, $sourceSeq, $epoch, $blocked, '1', $checkpoint);
        $receipt = $this->app->make(ApplyAuthorityChange::class)->apply(
            $this->fixture->space->externalId, $authority, $stream, $kind, $subject, $sourceSeq, $epoch, $blocked, '1', $key,
            $this->fixture->proof(ApplyAuthorityChange::ACTION, $resource, $key, $sourceSeq, $input),
            $checkpoint,
        );
        self::assertSame(CommandResultCode::Succeeded, $receipt->resultCode);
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
