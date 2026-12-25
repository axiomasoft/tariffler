<?php

declare(strict_types=1);

namespace Tariffler\Core\Tests\Access;

use PHPUnit\Framework\TestCase;
use Tariffler\Core\Access\DecideAccess;
use Tariffler\Core\Catalog\BuiltinFeatureEvaluator;
use Tariffler\Core\Data\CoverageCandidate;
use Tariffler\Core\Data\PlanTermView;
use Tariffler\Core\Data\Ref;
use Tariffler\Core\Enums\DecisionOutcome;
use Tariffler\Core\Enums\DecisionReason;
use Tariffler\Core\Enums\FeatureKind;
use Tariffler\Core\Enums\FundingMode;
use Tariffler\Core\Enums\OverridePolicy;
use Tariffler\Core\Enums\RuleState;

/**
 * Pure unit tests for DecideAccess::evaluatePure() — no Laravel container, no DB, no clock.
 */
final class DecideAccessPureTest extends TestCase
{
    public function test_evaluates_allowed_denied_missing_handler_and_missing_context_without_db_or_clock(): void
    {
        $scope = new Ref('test', 'org', 'tenant-1');
        $basis = new Ref('test', 'basis', 'budget-1');
        $payer = new Ref('test', 'account', 'payer-1');
        $candidate = new CoverageCandidate(
            'term-1', 'assign-1', 'rev-1', 'v1', 'direct', $scope,
            priority: 0, pathLength: 0, specificity: 3, fundingMode: FundingMode::Delegated,
            includedFunding: $basis, overageFunding: $basis, payerRef: $payer,
        );
        $enabledTerm = new PlanTermView(
            'term-1', 'journal', 'feat-1', 1, FeatureKind::Boolean,
            RuleState::Enabled, null, OverridePolicy::Forbidden, 'v1',
            BuiltinFeatureEvaluator::ID, '1', '1',
        );
        $deniedTerm = new PlanTermView(
            'term-2', 'journal', 'feat-1', 1, FeatureKind::Boolean,
            RuleState::Denied, null, OverridePolicy::Forbidden, 'v2',
            BuiltinFeatureEvaluator::ID, '1', '1',
        );
        $evaluator = new BuiltinFeatureEvaluator;

        // Allowed delegated decision.
        $allowed = DecideAccess::evaluatePure(
            $candidate, $enabledTerm, $evaluator, [], 'school', 'digest-v1', 7, [], historical: true, termRequiresContext: true,
        );
        self::assertSame(DecisionOutcome::Allow, $allowed->outcome);
        self::assertSame(DecisionReason::Delegated, $allowed->reason);
        self::assertSame('v1', $allowed->planVersionId);
        self::assertSame('assign-1', $allowed->assignmentId);
        self::assertSame(7, $allowed->policyEpoch);
        self::assertSame('digest-v1', $allowed->metadata['terms_digest']);
        self::assertSame($basis->key(), $allowed->includedFunding?->key());
        self::assertSame($payer->key(), $allowed->payerRef?->key());

        // Timezone mutation has zero effect on pure decision assembly.
        $prevTz = date_default_timezone_get();
        try {
            date_default_timezone_set('America/New_York');
            $allowedTz = DecideAccess::evaluatePure(
                $candidate, $enabledTerm, $evaluator, [], 'school', 'digest-v1', 7, [], historical: true, termRequiresContext: true,
            );
        } finally {
            date_default_timezone_set($prevTz);
        }
        self::assertEquals($allowed, $allowedTz);

        // Denied term.
        $denied = DecideAccess::evaluatePure(
            $candidate, $deniedTerm, $evaluator, [], 'school', 'digest-v2', 8, [], historical: true, termRequiresContext: true,
        );
        self::assertSame(DecisionOutcome::Deny, $denied->outcome);
        self::assertSame(DecisionReason::RuleDenied, $denied->reason);

        // Unknown/missing handler version ($evaluator === null) MUST fail closed (never Allow).
        $missingHandler = DecideAccess::evaluatePure(
            $candidate, $enabledTerm, null, [], 'school', 'digest-v1', 7, [], historical: true, termRequiresContext: true,
        );
        self::assertSame(DecisionOutcome::Unresolved, $missingHandler->outcome);
        self::assertSame(DecisionReason::HistoryUnavailable, $missingHandler->reason);
        self::assertNull($missingHandler->planVersionId);

        // Missing required context -> unresolved / context_required.
        $noContext = DecideAccess::evaluatePure(
            $candidate, $enabledTerm, $evaluator, [], null, 'digest-v1', 7, [], historical: true, termRequiresContext: true,
        );
        self::assertSame(DecisionOutcome::Unresolved, $noContext->outcome);
        self::assertSame(DecisionReason::ContextRequired, $noContext->reason);
        self::assertSame(7, $noContext->policyEpoch);

        // Historical read with missing version digest -> unresolved / history_unavailable.
        $noDigest = DecideAccess::evaluatePure(
            $candidate, $enabledTerm, $evaluator, [], 'school', null, 7, [], historical: true,
        );
        self::assertSame(DecisionOutcome::Unresolved, $noDigest->outcome);
        self::assertSame(DecisionReason::HistoryUnavailable, $noDigest->reason);

        // Null term -> Deny / NoRule with preserved terms_digest.
        $noRule = DecideAccess::evaluatePure(
            $candidate, null, null, [], 'school', 'digest-v1', 7, [], historical: true,
        );
        self::assertSame(DecisionOutcome::Deny, $noRule->outcome);
        self::assertSame(DecisionReason::NoRule, $noRule->reason);
        self::assertSame('digest-v1', $noRule->metadata['terms_digest']);
    }
}
