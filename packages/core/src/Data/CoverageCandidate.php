<?php

declare(strict_types=1);

namespace Tariffler\Core\Data;

use InvalidArgumentException;
use Tariffler\Core\Enums\FundingMode;

final readonly class CoverageCandidate
{
    public string $ruleRef;

    public string $assignmentId;

    public string $assignmentRevisionId;

    public string $planVersionId;

    /** @var list<AuthorityEvidence> */
    public array $evidences;

    /**
     * @param  list<CoverageHop>  $coveragePath
     * @param  array<string, mixed>  $conditions
     * @param  array<array-key, mixed>  $evidences
     */
    public function __construct(
        string $ruleRef,
        string $assignmentId,
        string $assignmentRevisionId,
        string $planVersionId,
        public string $coverageSelector,
        public Ref $scopeRef,
        public int $priority,
        public int $pathLength,
        public int $specificity,
        public FundingMode $fundingMode,
        public ?Ref $includedFunding = null,
        public ?Ref $overageFunding = null,
        public ?Ref $payerRef = null,
        public array $conditions = [],
        array $evidences = [],
        public array $coveragePath = [],
    ) {
        if ($pathLength < 0 || $specificity < 0 || (($overageFunding === null) !== ($payerRef === null))) {
            throw new InvalidArgumentException('Invalid coverage rank or funding.');
        }
        $validated = [];
        foreach ($evidences as $evidence) {
            if (! $evidence instanceof AuthorityEvidence) {
                throw new InvalidArgumentException('Coverage candidates require typed evidence.');
            }
            $validated[] = $evidence;
        }
        $this->evidences = $validated;
        $this->ruleRef = Ref::normalizeId($ruleRef);
        $this->assignmentId = Ref::normalizeId($assignmentId);
        $this->assignmentRevisionId = Ref::normalizeId($assignmentRevisionId);
        $this->planVersionId = Ref::normalizeId($planVersionId);
    }
}
