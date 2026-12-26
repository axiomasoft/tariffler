<?php

declare(strict_types=1);

namespace Tariffler\Core\Tests\Access;

use DateTimeImmutable;
use PHPUnit\Framework\TestCase;
use Tariffler\Core\Access\ResolveCoverage;
use Tariffler\Core\Data\AuthorityEvidence;
use Tariffler\Core\Data\CoverageCandidate;
use Tariffler\Core\Data\Ref;
use Tariffler\Core\Enums\DecisionReason;
use Tariffler\Core\Enums\EvidenceOutcome;
use Tariffler\Core\Enums\FundingMode;

/**
 * Pure unit tests for ResolveCoverage::selectPure() — no Laravel container, no DB, no clock.
 */
final class ResolveCoveragePureTest extends TestCase
{
    public function test_j5_e21_mixed_and_priority_ordering_across_permutations_and_duplicates(): void
    {
        $scope = new Ref('test', 'school', 'B');
        $included = new Ref('test', 'basis', 'ministry-budget');
        $overage = new Ref('test', 'basis', 'school-contract');
        $payer = new Ref('test', 'account', 'school-B');
        $directBasis = new Ref('test', 'basis', 'direct-school');
        $ev1 = $this->evidence('edge-1');
        $ev2 = $this->evidence('edge-2');

        $delegatedLow = new CoverageCandidate(
            'term-1', 'assign-m1', 'rev-1', 'v1', 'delegated-path-a', $scope,
            priority: 10, pathLength: 1, specificity: 1, fundingMode: FundingMode::Delegated,
            includedFunding: $included, overageFunding: $overage, payerRef: $payer, evidences: [$ev1],
        );
        $delegatedLowDup = new CoverageCandidate(
            'term-1', 'assign-m1', 'rev-1', 'v1', 'delegated-path-b', $scope,
            priority: 10, pathLength: 1, specificity: 1, fundingMode: FundingMode::Delegated,
            includedFunding: $included, overageFunding: $overage, payerRef: $payer, evidences: [$ev2, $ev1],
        );
        $delegatedWorsePriority = new CoverageCandidate(
            'term-2', 'assign-m2', 'rev-2', 'v2', 'delegated-worse', $scope,
            priority: 50, pathLength: 1, specificity: 1, fundingMode: FundingMode::Delegated,
            includedFunding: new Ref('test', 'basis', 'worse'),
            overageFunding: new Ref('test', 'basis', 'worse-over'),
            payerRef: new Ref('test', 'account', 'M2'),
        );

        $termIds = ['v1' => 'term-1', 'v2' => 'term-2'];
        $input = [$delegatedWorsePriority, $delegatedLowDup, $delegatedLow];
        $snapshotBefore = $input;

        $first = ResolveCoverage::selectPure($input, termIdsByVersion: $termIds);
        // Input array must never be mutated.
        self::assertSame($snapshotBefore, $input);

        self::assertNull($first['reason']);
        self::assertNotNull($first['winner']);
        self::assertSame(3, $first['eligible_count']);
        // E2.1/mixed: verify includedFunding, overageFunding, payerRef.
        self::assertSame($included->key(), $first['winner']->includedFunding?->key());
        self::assertSame($overage->key(), $first['winner']->overageFunding?->key());
        self::assertSame($payer->key(), $first['winner']->payerRef?->key());
        self::assertSame(FundingMode::Delegated, $first['winner']->fundingMode);
        // Equivalent candidates merge and deduplicate evidences canonically.
        self::assertCount(2, $first['winner']->evidences);

        // Permutations + duplicates yield identical winner, funding, payer, evidence count.
        $permutations = [
            [$delegatedLow, $delegatedLowDup, $delegatedWorsePriority],
            [$delegatedLowDup, $delegatedWorsePriority, $delegatedLow],
            [$delegatedLow, $delegatedLow, $delegatedLowDup, $delegatedWorsePriority],
        ];
        foreach ($permutations as $perm) {
            $result = ResolveCoverage::selectPure($perm, termIdsByVersion: $termIds);
            self::assertNull($result['reason']);
            self::assertNotNull($result['winner']);
            self::assertSame($first['winner']->includedFunding->key(), $result['winner']->includedFunding->key());
            self::assertSame($first['winner']->overageFunding->key(), $result['winner']->overageFunding->key());
            self::assertSame($first['winner']->payerRef->key(), $result['winner']->payerRef->key());
            self::assertSame($first['winner']->assignmentId, $result['winner']->assignmentId);
            self::assertSame($first['winner']->evidences, $result['winner']->evidences);
        }

        // Direct candidate always beats delegated candidate regardless of input order.
        $direct = new CoverageCandidate(
            'term-d', 'assign-d', 'rev-d', 'v1', 'direct', $scope,
            priority: 100, pathLength: 0, specificity: 0, fundingMode: FundingMode::SelfPay,
            includedFunding: $directBasis, overageFunding: $directBasis, payerRef: $payer,
        );
        foreach ([[$delegatedLow, $direct], [$direct, $delegatedLow]] as $pair) {
            $res = ResolveCoverage::selectPure($pair, termIdsByVersion: $termIds);
            self::assertNull($res['reason']);
            self::assertNotNull($res['winner']);
            self::assertSame(FundingMode::SelfPay, $res['winner']->fundingMode);
            self::assertSame($directBasis->key(), $res['winner']->includedFunding?->key());
            self::assertSame('lower_rank', $res['dispositions'][1]['disposition']);
        }
    }

    public function test_e21_tie_with_different_payers_returns_ambiguous_without_payer_across_all_permutations(): void
    {
        $scope = new Ref('test', 'school', 'B');
        $m1 = new CoverageCandidate(
            'term-1', 'assign-m1', 'rev-1', 'v1', 'path-m1', $scope,
            priority: 0, pathLength: 1, specificity: 1, fundingMode: FundingMode::Delegated,
            includedFunding: new Ref('test', 'basis', 'budget-m1'),
            overageFunding: new Ref('test', 'basis', 'over-m1'),
            payerRef: new Ref('test', 'account', 'M1'),
            evidences: [$this->evidence('m1')],
        );
        $m2 = new CoverageCandidate(
            'term-1', 'assign-m2', 'rev-1', 'v1', 'path-m2', $scope,
            priority: 0, pathLength: 1, specificity: 1, fundingMode: FundingMode::Delegated,
            includedFunding: new Ref('test', 'basis', 'budget-m2'),
            overageFunding: new Ref('test', 'basis', 'over-m2'),
            payerRef: new Ref('test', 'account', 'M2'),
            evidences: [$this->evidence('m2')],
        );
        $worse = new CoverageCandidate(
            'term-1', 'assign-m3', 'rev-1', 'v1', 'path-m3', $scope,
            priority: 99, pathLength: 2, specificity: 0, fundingMode: FundingMode::Delegated,
            includedFunding: new Ref('test', 'basis', 'budget-m3'),
        );

        foreach ([[$m1, $m2], [$m2, $m1], [$worse, $m2, $m1], [$m1, $m2, $m1]] as $order) {
            $before = $order;
            $result = ResolveCoverage::selectPure($order, termIdsByVersion: ['v1' => 'term-1']);
            self::assertSame($before, $order);
            self::assertNull($result['winner']);
            self::assertSame(DecisionReason::AmbiguousCoverage, $result['reason']);
            self::assertSame(count($order), $result['eligible_count']);
            self::assertSame('ambiguous_coverage', $result['dispositions'][0]['disposition']);
            self::assertSame('ambiguous_coverage', $result['dispositions'][1]['disposition']);
        }
    }

    public function test_e23_cardinality_and_unresolved_chain_handling(): void
    {
        $scope = new Ref('test', 'school', 'B');
        // Cardinality 0
        $empty = ResolveCoverage::selectPure([]);
        self::assertNull($empty['winner']);
        self::assertNull($empty['reason']);
        self::assertSame(0, $empty['eligible_count']);

        // Cardinality 0 with unresolved chain -> unresolved_chain
        $emptyUnresolved = ResolveCoverage::selectPure([], unresolvedChain: true);
        self::assertNull($emptyUnresolved['winner']);
        self::assertSame(DecisionReason::UnresolvedChain, $emptyUnresolved['reason']);
        self::assertSame(0, $emptyUnresolved['eligible_count']);

        // Cardinality 1 (delegated boolean coverage edge)
        $c1 = new CoverageCandidate(
            'term-bool', 'assign-1', 'rev-1', 'v1', 'sponsor-edge', $scope,
            priority: 0, pathLength: 1, specificity: 1, fundingMode: FundingMode::Delegated,
            includedFunding: new Ref('test', 'basis', 'ministry-budget'),
        );
        $one = ResolveCoverage::selectPure([$c1]);
        self::assertNull($one['reason']);
        self::assertSame(1, $one['eligible_count']);
        self::assertSame('assign-1', $one['winner']?->assignmentId);

        // Unresolved chain blocks delegated winner, preserves direct winner.
        $oneUnresolved = ResolveCoverage::selectPure([$c1], unresolvedChain: true);
        self::assertNull($oneUnresolved['winner']);
        self::assertSame(DecisionReason::UnresolvedChain, $oneUnresolved['reason']);

        // Cardinality 2 (direct + delegated with unresolved chain)
        $direct = new CoverageCandidate(
            'term-bool', 'assign-direct', 'rev-d', 'v1', 'direct', $scope,
            priority: 0, pathLength: 0, specificity: 1, fundingMode: FundingMode::None,
        );
        $two = ResolveCoverage::selectPure([$c1, $direct], unresolvedChain: true);
        self::assertNull($two['reason']);
        self::assertSame(2, $two['eligible_count']);
        self::assertSame('assign-direct', $two['winner']?->assignmentId);
    }

    private function evidence(string $subjectId): AuthorityEvidence
    {
        $start = new DateTimeImmutable('2026-04-15T00:00:00Z');

        return new AuthorityEvidence(
            new Ref('test', 'authority', 'identity'),
            new Ref('test', 'stream', 'delegation'),
            new Ref('test', 'edge', $subjectId),
            expectedEpoch: 1,
            minimumSourceSeq: 1,
            checkedAt: $start,
            validUntil: $start->modify('+5 minutes'),
            scope: 'decide',
            outcome: EvidenceOutcome::Allow,
        );
    }
}
