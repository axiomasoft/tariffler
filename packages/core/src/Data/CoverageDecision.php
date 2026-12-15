<?php

declare(strict_types=1);

namespace Tariffler\Core\Data;

use Tariffler\Core\Enums\DecisionOutcome;
use Tariffler\Core\Enums\DecisionReason;
use Tariffler\Core\Enums\FundingMode;
use Tariffler\Core\Enums\RuleState;

final readonly class CoverageDecision
{
    /** @var array<string, mixed> */
    public array $evaluatedAttributes;

    public ?string $planVersionId;

    public ?string $assignmentId;

    public ?string $assignmentRevisionId;

    public ?string $termId;

    public ?string $originVersionId;

    /**
     * @param  list<CoverageHop>  $coveragePath
     * @param  array<string,mixed>|null  $evaluatedAttributes
     * @param  list<AuthorityEvidence>  $verifiedEvidences
     * @param  array<string, mixed>  $metadata
     * @param  array<string, mixed>  $attributes
     */
    public function __construct(
        public DecisionOutcome $outcome,
        public DecisionReason $reason,
        ?string $planVersionId = null,
        ?string $assignmentId = null,
        ?string $assignmentRevisionId = null,
        ?string $termId = null,
        public ?RuleState $ruleState = null,
        public ?string $limitMinor = null,
        public ?int $policyEpoch = null,
        ?string $originVersionId = null,
        public ?FundingMode $fundingMode = null,
        public ?string $coverageSelector = null,
        public ?Ref $scopeRef = null,
        public ?Ref $includedFunding = null,
        public ?Ref $overageFunding = null,
        public ?Ref $payerRef = null,
        public array $verifiedEvidences = [],
        public array $metadata = [],
        public array $attributes = [],
        public ?string $meterPolicyRef = null,
        ?array $evaluatedAttributes = null,
        public array $coveragePath = [],
    ) {
        $this->evaluatedAttributes = $evaluatedAttributes ?? $attributes;
        PlanTermView::validateLimit($ruleState ?? RuleState::Denied, $limitMinor);
        $this->planVersionId = Ref::normalizeId($planVersionId);
        $this->assignmentId = Ref::normalizeId($assignmentId);
        $this->assignmentRevisionId = Ref::normalizeId($assignmentRevisionId);
        $this->termId = Ref::normalizeId($termId);
        $this->originVersionId = Ref::normalizeId($originVersionId);
    }
}
