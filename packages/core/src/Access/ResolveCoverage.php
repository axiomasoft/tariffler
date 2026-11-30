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

    public function resolve(AccessQuery $query, AuthorityProof $proof, PolicyView $policy, ?CoverageTrace $trace = null): CoverageCandidate|DecisionReason|null
    {
        $policy->resetUnresolvedCoverageChain();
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

        return $this->select($candidates, $policy, $query->featureKey, $trace);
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
    private function select(array $candidates, PolicyView $policy, string $featureKey, ?CoverageTrace $trace): CoverageCandidate|DecisionReason|null
    {
        $unresolvedChain = $policy->hasUnresolvedCoverageChain();
        if ($candidates === []) {
            return $unresolvedChain ? DecisionReason::UnresolvedChain : null;
        }

        usort($candidates, fn (CoverageCandidate $a, CoverageCandidate $b): int => $this->rank($a) <=> $this->rank($b));
        $winner = $candidates[0];
        $rank = $this->rank($winner);
        $evidences = $winner->evidences;
        $agreement = null;
        $failure = $unresolvedChain && $winner->fundingMode === FundingMode::Delegated ? DecisionReason::UnresolvedChain : null;
        if ($failure === null) {
            foreach (array_slice($candidates, 1) as $candidate) {
                if ($this->rank($candidate) !== $rank) {
                    break;
                }
                $agreement ??= $this->agreement($winner, $policy, $featureKey);
                if ($this->agreement($candidate, $policy, $featureKey) !== $agreement) {
                    $failure = DecisionReason::AmbiguousCoverage;
                    break;
                }
                array_push($evidences, ...$candidate->evidences);
            }
        }

        if ($trace !== null) {
            foreach ($candidates as $index => $candidate) {
                $trace->record($candidate, match (true) {
                    $this->rank($candidate) !== $rank => 'lower_rank',
                    $failure !== null => $failure->value,
                    $index === 0 => 'selected',
                    default => 'equivalent',
                });
            }
        }
        if ($failure !== null) {
            return $failure;
        }

        if ($evidences === $winner->evidences) {
            return $winner;
        }

        return new CoverageCandidate(
            $winner->ruleRef, $winner->assignmentId, $winner->assignmentRevisionId, $winner->planVersionId,
            $winner->coverageSelector, $winner->scopeRef, $winner->priority, $winner->pathLength, $winner->specificity,
            $winner->fundingMode, $winner->includedFunding, $winner->overageFunding, $winner->payerRef,
            $winner->conditions, $evidences, $winner->coveragePath,
        );
    }

    /** @return array{int, int, int, int} */
    private function rank(CoverageCandidate $candidate): array
    {
        return [$candidate->fundingMode === FundingMode::Delegated ? 1 : 0, $candidate->pathLength, -$candidate->specificity, $candidate->priority];
    }

    private function agreement(CoverageCandidate $candidate, PolicyView $policy, string $featureKey): string
    {
        if ($candidate->fundingMode === FundingMode::Delegated) {
            return CanonicalJson::encode([
                $candidate->assignmentId, $candidate->includedFunding, $candidate->overageFunding, $candidate->payerRef,
                $policy->term($candidate->planVersionId, $featureKey)?->id,
            ]);
        }

        return CanonicalJson::encode([
            $candidate->ruleRef, $candidate->planVersionId, $candidate->assignmentId, $candidate->assignmentRevisionId,
            $candidate->coverageSelector, $candidate->scopeRef, $candidate->fundingMode->value, $candidate->includedFunding,
            $candidate->overageFunding, $candidate->payerRef, (object) $candidate->conditions,
        ]);
    }
}
