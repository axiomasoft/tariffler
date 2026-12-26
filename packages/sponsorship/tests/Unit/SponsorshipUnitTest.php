<?php

declare(strict_types=1);

namespace Tariffler\Sponsorship\Tests\Unit;

use DateTimeImmutable;
use InvalidArgumentException;
use Packman\Schema\Enums\SchemaLifecycle;
use Packman\Schema\Enums\SchemaScope;
use PHPUnit\Framework\TestCase;
use Tariffler\Core\Data\AdminProof;
use Tariffler\Core\Data\AuthorityEvidence;
use Tariffler\Core\Data\Ref;
use Tariffler\Core\Enums\EvidenceOutcome;
use Tariffler\Core\Storage\CatalogStore;
use Tariffler\Core\Storage\CommandJournal;
use Tariffler\Sponsorship\Coverage\CoverageEdge;
use Tariffler\Sponsorship\Coverage\CoveragePeriod;
use Tariffler\Sponsorship\Coverage\CoverageRelationship;
use Tariffler\Sponsorship\Coverage\CoverageStore;
use Tariffler\Sponsorship\Coverage\SetCoverage;
use Tariffler\Sponsorship\SponsorshipPlugin;
use Tariffler\Sponsorship\SponsorshipSchemaSets;

final class SponsorshipUnitTest extends TestCase
{
    private const string ASSIGNMENT = '11111111-1111-4111-8111-111111111111';

    private const string SPACE = '22222222-2222-4222-8222-222222222222';

    public function test_coverage_relationship_matches_authority_evidence_key(): void
    {
        $authority = new Ref('acme', 'authority', 'sponsor-link');
        $stream = new Ref('acme', 'stream', 'default');
        $subject = new Ref('acme', 'org', 'school-a');
        $rel = new CoverageRelationship($authority, $stream, $subject);
        $evidence = new AuthorityEvidence(
            authorityRef: $authority,
            streamScopeRef: $stream,
            subjectScopeRef: $subject,
            expectedEpoch: 1,
            minimumSourceSeq: 1,
            checkedAt: new DateTimeImmutable('2026-01-01T00:00:00Z'),
            validUntil: new DateTimeImmutable('2026-12-31T00:00:00Z'),
            scope: 'decide',
            outcome: EvidenceOutcome::Allow,
        );

        self::assertSame($rel->storageKey(), CoverageRelationship::key($evidence));
    }

    public function test_coverage_period_and_edge_fields_normalize_ids(): void
    {
        $from = new DateTimeImmutable('2026-01-01T00:00:00Z');
        $until = new DateTimeImmutable('2026-06-01T00:00:00Z');
        $period = new CoveragePeriod($from, $until);
        self::assertSame(CatalogStore::validRange($from, $until), $period->range);

        $rel = new CoverageRelationship(
            new Ref('acme', 'authority', 'a1'),
            new Ref('acme', 'stream', 's1'),
            new Ref('acme', 'org', 'o1'),
        );
        $edge = new CoverageEdge(
            assignmentId: strtoupper(self::ASSIGNMENT),
            from: new Ref('acme', 'org', 'sponsor'),
            beneficiary: new Ref('acme', 'org', 'school'),
            relationship: $rel,
            serviceContext: 'SVC-A',
            featureSelector: 'ai.*',
            priority: 10,
            delegable: true,
            includedBasis: new Ref('acme', 'basis', 'inc'),
            overageBasis: new Ref('acme', 'basis', 'ovg'),
            payer: new Ref('acme', 'payer', 'p1'),
        );

        self::assertSame(self::ASSIGNMENT, $edge->assignmentId);
        self::assertSame('SVC-A', $edge->serviceContext);
        $fields = $edge->fields();
        self::assertSame('delegated', $fields['mode']);
        self::assertSame('ai.*', $fields['feature_selector']);
        self::assertSame(10, $fields['priority']);
        self::assertTrue($fields['delegable']);
        self::assertSame($rel->storageKey(), $fields['relationship_evidence']);
        self::assertSame(
            ['valid' => $period->range, ...$fields],
            SetCoverage::input($edge, $period),
        );
    }

    public function test_coverage_edge_rejects_invalid_arguments(): void
    {
        $rel = new CoverageRelationship(
            new Ref('acme', 'authority', 'a1'),
            new Ref('acme', 'stream', 's1'),
            new Ref('acme', 'org', 'o1'),
        );
        $from = new Ref('acme', 'org', 'sponsor');
        $to = new Ref('acme', 'org', 'school');

        $invalidCases = [
            fn () => new CoverageEdge('not-a-uuid', $from, $to, $rel),
            fn () => new CoverageEdge(self::ASSIGNMENT, $from, $to, $rel, serviceContext: ''),
            fn () => new CoverageEdge(self::ASSIGNMENT, $from, $to, $rel, featureSelector: ''),
            fn () => new CoverageEdge(self::ASSIGNMENT, $from, $to, $rel, priority: -2147483649),
            fn () => new CoverageEdge(self::ASSIGNMENT, $from, $to, $rel, overageBasis: new Ref('acme', 'basis', 'ovg')),
            fn () => new CoverageEdge(self::ASSIGNMENT, $from, $to, $rel, payer: new Ref('acme', 'payer', 'p1')),
        ];

        foreach ($invalidCases as $case) {
            try {
                $case();
                self::fail('Expected InvalidArgumentException.');
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_set_coverage_rejects_invalid_key_revision_and_space_before_db(): void
    {
        $plugin = new SponsorshipPlugin;
        $manifest = $plugin->manifest();
        self::assertSame('tariffler.sponsorship', $manifest->id);
        self::assertSame(['tariffler.core'], $manifest->requires);
        self::assertSame(['pgsql'], $manifest->databases);
        self::assertDirectoryExists($plugin->migrationPath());
        self::assertSame([SponsorshipSchemaSets::class], $plugin->schemaSetProviders());

        $sets = (new SponsorshipSchemaSets)->sets();
        self::assertCount(1, $sets);
        self::assertSame('axiomasoft/tariffler-sponsorship', $sets[0]->package);
        self::assertSame('central', $sets[0]->name);
        self::assertSame(SchemaScope::Central, $sets[0]->scope);
        self::assertSame(SchemaLifecycle::Platform, $sets[0]->lifecycle);
        self::assertSame(['pgsql'], $sets[0]->drivers);
        self::assertSame(['axiomasoft/tariffler:central'], $sets[0]->prerequisiteSets);

        $edge = new CoverageEdge(
            self::ASSIGNMENT,
            new Ref('acme', 'org', 'sponsor'),
            new Ref('acme', 'org', 'school'),
            new CoverageRelationship(
                new Ref('acme', 'authority', 'a1'),
                new Ref('acme', 'stream', 's1'),
                new Ref('acme', 'org', 'o1'),
            ),
        );
        $period = new CoveragePeriod(new DateTimeImmutable('2026-01-01T00:00:00Z'));
        $actor = new Ref('acme', 'actor', 'admin');
        $source = new Ref('acme', 'source', 'admin');
        $validUntil = new DateTimeImmutable('+1 hour');
        $digest = AdminProof::digest($actor, $source, self::SPACE, SetCoverage::ACTION, 'cov-1', 'op-1', 0, SetCoverage::input($edge, $period));
        $proof = new AdminProof($actor, $source, self::SPACE, SetCoverage::ACTION, 'cov-1', 'op-1', $digest, $validUntil);

        $service = new SetCoverage(new CatalogStore(new CommandJournal), new CoverageStore);
        foreach ([
            ['', 0, $proof],
            ['cov-1', -1, $proof],
            ['cov-1', 0, new AdminProof($actor, $source, 'not-a-uuid', SetCoverage::ACTION, 'cov-1', 'op-1', $digest, $validUntil)],
        ] as [$key, $rev, $p]) {
            try {
                $service->setCoverage($key, $rev, $edge, $period, $p);
                self::fail('Expected InvalidArgumentException.');
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }
}
