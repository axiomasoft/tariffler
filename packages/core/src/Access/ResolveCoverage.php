<?php

declare(strict_types=1);

namespace Tariffler\Core\Access;

use Packman\Plugins\Contracts\Contributions\Extensions;
use stdClass;
use Tariffler\Core\Contracts\CoverageContributor;
use Tariffler\Core\Data\AccessQuery;
use Tariffler\Core\Data\AuthorityProof;
use Tariffler\Core\Data\CanonicalJson;
use Tariffler\Core\Data\CoverageCandidate;
use Tariffler\Core\Data\Ref;
use Tariffler\Core\Enums\DecisionReason;
use Tariffler\Core\Enums\FundingMode;
use Tariffler\Core\Storage\CatalogStore;

/** @phpstan-import-type AssignmentRow from CatalogStore */
final readonly class ResolveCoverage
{
    public function __construct(private Extensions $extensions) {}

    public function resolve(AccessQuery $query, AuthorityProof $proof, PolicyView $policy): CoverageCandidate|DecisionReason|null
    {
        if ($policy->locallyBlocked($query)) {
            return DecisionReason::LocalBlock;
        }

        $candidates = [];
        $selfPay = false;
        foreach ($policy->assignments($query) as $row) {
            $candidate = $this->direct($query, $policy, $row);
            $selfPay = $selfPay || $candidate->fundingMode === FundingMode::SelfPay;
            $candidates[] = $candidate;
        }

        if (! $selfPay) {
            foreach ($this->extensions->resolve(CoverageContributor::class) as $contributor) {
                array_push($candidates, ...$contributor->candidates($query, $proof, $policy));
            }
        }

        return $this->select($candidates);
    }

    /** @param AssignmentRow $row */
    private function direct(AccessQuery $query, PolicyView $policy, stdClass $row): CoverageCandidate
    {
        $term = $policy->term($row->plan_version_id, $query->featureKey);

        return new CoverageCandidate(
            $term->id ?? $row->plan_version_id, $row->assignment_id, $row->id, $row->plan_version_id,
            'direct', $query->beneficiary, (int) $row->priority, 0,
            (Ref::normalizeId($row->service_context) === $query->serviceContext ? 2 : 0) + ($term === null ? 0 : 1),
            FundingMode::from($row->funding_mode),
            Ref::fromKey($row->included_basis_ref), Ref::fromKey($row->overage_basis_ref), Ref::fromKey($row->payer_ref),
            [
                'agreement' => Ref::fromKey($row->agreement_ref),
                'agreement_revision' => $row->agreement_revision,
                'component' => Ref::fromKey($row->component_ref),
            ],
        );
    }

    /** @param list<CoverageCandidate> $candidates */
    private function select(array $candidates): CoverageCandidate|DecisionReason|null
    {
        if ($candidates === []) {
            return null;
        }

        usort($candidates, fn (CoverageCandidate $a, CoverageCandidate $b): int => $this->rank($a) <=> $this->rank($b));
        $winner = $candidates[0];
        $rank = $this->rank($winner);
        $conditions = $this->conditions($winner);
        $evidences = $winner->evidences;
        foreach (array_slice($candidates, 1) as $candidate) {
            if ($this->rank($candidate) !== $rank) {
                break;
            }
            if ($this->conditions($candidate) !== $conditions) {
                return DecisionReason::AmbiguousCoverage;
            }
            array_push($evidences, ...$candidate->evidences);
        }

        if ($evidences === $winner->evidences) {
            return $winner;
        }

        return new CoverageCandidate(
            $winner->ruleRef, $winner->assignmentId, $winner->assignmentRevisionId, $winner->planVersionId,
            $winner->coverageSelector, $winner->scopeRef, $winner->priority, $winner->pathLength, $winner->specificity,
            $winner->fundingMode, $winner->includedFunding, $winner->overageFunding, $winner->payerRef,
            $winner->conditions, $evidences,
        );
    }

    /** @return array{int, int, int, int} */
    private function rank(CoverageCandidate $candidate): array
    {
        return [$candidate->fundingMode === FundingMode::Delegated ? 1 : 0, $candidate->pathLength, -$candidate->specificity, $candidate->priority];
    }

    private function conditions(CoverageCandidate $candidate): string
    {
        return CanonicalJson::encode([
            $candidate->ruleRef, $candidate->planVersionId, $candidate->assignmentId, $candidate->assignmentRevisionId,
            $candidate->coverageSelector, $candidate->scopeRef, $candidate->fundingMode->value, $candidate->includedFunding,
            $candidate->overageFunding, $candidate->payerRef, (object) $candidate->conditions,
        ]);
    }
}
