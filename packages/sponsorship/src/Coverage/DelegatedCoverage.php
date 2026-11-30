<?php

declare(strict_types=1);

namespace Tariffler\Sponsorship\Coverage;

use LogicException;
use stdClass;
use Tariffler\Core\Access\PolicyView;
use Tariffler\Core\Contracts\CoverageContributor;
use Tariffler\Core\Data\AccessQuery;
use Tariffler\Core\Data\AuthorityEvidence;
use Tariffler\Core\Data\AuthorityProof;
use Tariffler\Core\Data\CanonicalJson;
use Tariffler\Core\Data\CoverageCandidate;
use Tariffler\Core\Data\CoverageHop;
use Tariffler\Core\Data\Ref;
use Tariffler\Core\Enums\EvidenceOutcome;
use Tariffler\Core\Enums\FundingMode;

/** @phpstan-import-type EdgeRow from CoverageStore */
final readonly class DelegatedCoverage implements CoverageContributor
{
    public function __construct(private CoverageStore $store) {}

    public function candidates(AccessQuery $query, AuthorityProof $proof, PolicyView $policyView): array
    {
        // DecideAccess verifies these proofs on the same policy snapshot before invoking contributors.
        $proofs = [];
        foreach ($proof->evidences as $evidence) {
            if ($evidence->outcome === EvidenceOutcome::Allow && $evidence->scope === $proof->action) {
                $proofs[CoverageRelationship::key($evidence)][] = $evidence;
            }
        }

        $candidates = [];
        $visited = [$query->beneficiary->key() => true];
        foreach ($this->store->incoming($policyView, $query, $query->beneficiary) as $edge) {
            $this->follow($query, $policyView, $edge, $edge, $visited, $proofs, [], [], 0, $candidates);
        }

        return $candidates;
    }

    /**
     * @param  EdgeRow  $edge
     * @param  EdgeRow  $terminal
     * @param  array<string, true>  $visited
     * @param  array<string, list<AuthorityEvidence>>  $proofs
     * @param  list<CoverageHop>  $path
     * @param  list<AuthorityEvidence>  $pathEvidence
     * @param  list<CoverageCandidate>  $candidates
     */
    private function follow(
        AccessQuery $query,
        PolicyView $policy,
        stdClass $edge,
        stdClass $terminal,
        array $visited,
        array $proofs,
        array $pathEvidence,
        array $path,
        int $specificity,
        array &$candidates,
    ): void {
        $from = Ref::fromKey($edge->from_ref) ?? throw new LogicException('Coverage requires a source.');
        $node = $from->key();
        $relationship = CanonicalJson::encode(json_decode($edge->relationship_key, flags: JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING));
        if (isset($visited[$node]) || ! isset($proofs[$relationship])) {
            $policy->reportUnresolvedCoverageChain();

            return;
        }
        $beneficiary = Ref::fromKey($edge->beneficiary_ref) ?? throw new LogicException('Coverage requires a beneficiary.');
        array_unshift($path, new CoverageHop($edge->coverage_key, $from, $beneficiary));
        $visited[$node] = true;
        $specificity |= ($edge->service_context !== null ? 2 : 0) | ($edge->feature_selector === '*' ? 0 : 1);
        array_push($pathEvidence, ...$proofs[$relationship]);
        $root = $policy->sponsorAssignment($edge->sponsor_assignment_id, $from, $query->serviceContext);
        if ($root !== null) {
            $term = $policy->term($root->plan_version_id, $query->featureKey);
            if ($term !== null) {
                $specificity |= $root->service_context !== null ? 2 : 0;
                $candidates[] = new CoverageCandidate(
                    $term->id, $root->assignment_id, $root->id, $root->plan_version_id,
                    $terminal->coverage_key, $query->beneficiary, $terminal->priority, count($visited) - 1, $specificity,
                    FundingMode::Delegated, Ref::fromKey($terminal->included_basis_ref), Ref::fromKey($terminal->overage_basis_ref),
                    Ref::fromKey($terminal->payer_ref), evidences: $pathEvidence, coveragePath: $path,
                );
            }

            return;
        }

        $parents = array_filter(
            $this->store->incoming($policy, $query, $from, $edge->sponsor_assignment_id),
            static fn (stdClass $parent): bool => $parent->delegable,
        );
        if ($parents === []) {
            $policy->reportUnresolvedCoverageChain();
        }
        foreach ($parents as $parent) {
            $this->follow($query, $policy, $parent, $terminal, $visited, $proofs, $pathEvidence, $path, $specificity, $candidates);
        }
    }
}
