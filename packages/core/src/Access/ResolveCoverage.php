<?php

declare(strict_types=1);

namespace Tariffler\Core\Access;

use DateTimeZone;
use Packman\Plugins\Contracts\Contributions\Extensions;
use stdClass;
use Tariffler\Core\Contracts\CoverageContributor;
use Tariffler\Core\Data\AccessQuery;
use Tariffler\Core\Data\AuthorityEvidence;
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

    /**
     * Pure deterministic selection from an already-materialized candidate list.
     * Does not mutate the input array, access storage, the container, or the system clock.
     *
     * @param  list<CoverageCandidate>  $candidates
     * @param  array<string, ?string>  $termIdsByVersion  Normalized planVersionId => pinned term ID.
     * @return array{
     *     winner: ?CoverageCandidate,
     *     reason: ?DecisionReason,
     *     dispositions: list<array{candidate: CoverageCandidate, disposition: string}>,
     *     eligible_count: int
     * }
     */
    public static function selectPure(
        array $candidates,
        bool $unresolvedChain = false,
        array $termIdsByVersion = [],
    ): array {
        if ($candidates === []) {
            return [
                'winner' => null,
                'reason' => $unresolvedChain ? DecisionReason::UnresolvedChain : null,
                'dispositions' => [],
                'eligible_count' => 0,
            ];
        }

        $entries = [];
        foreach ($candidates as $candidate) {
            $entries[] = [
                'candidate' => $candidate,
                'rank' => self::rankOf($candidate),
                'agreement' => self::agreementKey($candidate, $termIdsByVersion),
            ];
        }
        usort($entries, static fn (array $a, array $b): int => [
            $a['rank'],
            $a['candidate']->coverageSelector,
            $a['agreement'],
            $a['candidate']->assignmentId,
            $a['candidate']->assignmentRevisionId,
        ] <=> [
            $b['rank'],
            $b['candidate']->coverageSelector,
            $b['agreement'],
            $b['candidate']->assignmentId,
            $b['candidate']->assignmentRevisionId,
        ]);

        $winner = $entries[0]['candidate'];
        $rank = $entries[0]['rank'];
        $agreement = $entries[0]['agreement'];
        $mergedEvidences = $winner->evidences;
        $failure = $unresolvedChain && $winner->fundingMode === FundingMode::Delegated
            ? DecisionReason::UnresolvedChain
            : null;

        if ($failure === null) {
            for ($i = 1, $count = count($entries); $i < $count; $i++) {
                if ($entries[$i]['rank'] !== $rank) {
                    break;
                }
                if ($entries[$i]['agreement'] !== $agreement) {
                    $failure = DecisionReason::AmbiguousCoverage;
                    break;
                }
                array_push($mergedEvidences, ...$entries[$i]['candidate']->evidences);
            }
        }

        $dispositions = [];
        foreach ($entries as $index => $entry) {
            $dispositions[] = [
                'candidate' => $entry['candidate'],
                'disposition' => match (true) {
                    $entry['rank'] !== $rank => 'lower_rank',
                    $failure !== null => $failure->value,
                    $index === 0 => 'selected',
                    default => 'equivalent',
                },
            ];
        }

        if ($failure !== null) {
            return [
                'winner' => null,
                'reason' => $failure,
                'dispositions' => $dispositions,
                'eligible_count' => count($entries),
            ];
        }

        $uniqueEvidences = self::deduplicateEvidences($mergedEvidences);
        if ($uniqueEvidences !== $winner->evidences) {
            $winner = new CoverageCandidate(
                $winner->ruleRef, $winner->assignmentId, $winner->assignmentRevisionId, $winner->planVersionId,
                $winner->coverageSelector, $winner->scopeRef, $winner->priority, $winner->pathLength, $winner->specificity,
                $winner->fundingMode, $winner->includedFunding, $winner->overageFunding, $winner->payerRef,
                $winner->conditions, $uniqueEvidences, $winner->coveragePath,
            );
        }

        return [
            'winner' => $winner,
            'reason' => null,
            'dispositions' => $dispositions,
            'eligible_count' => count($entries),
        ];
    }

    /** @param list<CoverageCandidate> $candidates */
    private function select(array $candidates, PolicyView $policy, string $featureKey, ?CoverageTrace $trace): CoverageCandidate|DecisionReason|null
    {
        $termIdsByVersion = [];
        if (count($candidates) > 1) {
            $bestRank = null;
            foreach ($candidates as $candidate) {
                $rank = self::rankOf($candidate);
                if ($bestRank === null || $rank < $bestRank) {
                    $bestRank = $rank;
                }
            }
            foreach ($candidates as $candidate) {
                if (self::rankOf($candidate) === $bestRank && $candidate->fundingMode === FundingMode::Delegated) {
                    $versionId = $candidate->planVersionId;
                    if (! array_key_exists($versionId, $termIdsByVersion)) {
                        $termIdsByVersion[$versionId] = $policy->term($versionId, $featureKey)?->id;
                    }
                }
            }
        }

        $result = self::selectPure($candidates, $policy->hasUnresolvedCoverageChain(), $termIdsByVersion);
        if ($trace !== null) {
            foreach ($result['dispositions'] as $entry) {
                $trace->record($entry['candidate'], $entry['disposition']);
            }
        }

        return $result['reason'] ?? $result['winner'];
    }

    /** @return array{int, int, int, int} */
    private static function rankOf(CoverageCandidate $candidate): array
    {
        return [$candidate->fundingMode === FundingMode::Delegated ? 1 : 0, $candidate->pathLength, -$candidate->specificity, $candidate->priority];
    }

    /** @param array<string, ?string> $termIdsByVersion */
    private static function agreementKey(CoverageCandidate $candidate, array $termIdsByVersion): string
    {
        if ($candidate->fundingMode === FundingMode::Delegated) {
            return CanonicalJson::encode([
                $candidate->assignmentId, $candidate->includedFunding, $candidate->overageFunding, $candidate->payerRef,
                $termIdsByVersion[$candidate->planVersionId] ?? null,
            ]);
        }

        return CanonicalJson::encode([
            $candidate->ruleRef, $candidate->planVersionId, $candidate->assignmentId, $candidate->assignmentRevisionId,
            $candidate->coverageSelector, $candidate->scopeRef, $candidate->fundingMode->value, $candidate->includedFunding,
            $candidate->overageFunding, $candidate->payerRef, (object) $candidate->conditions,
        ]);
    }

    /**
     * @param  list<AuthorityEvidence>  $evidences
     * @return list<AuthorityEvidence>
     */
    private static function deduplicateEvidences(array $evidences): array
    {
        if (count($evidences) <= 1) {
            return $evidences;
        }
        $utc = new DateTimeZone('UTC');
        $byKey = [];
        foreach ($evidences as $evidence) {
            $key = CanonicalJson::encode([
                $evidence->authorityRef->key(),
                $evidence->streamScopeRef->key(),
                $evidence->subjectScopeRef->key(),
                $evidence->expectedEpoch,
                $evidence->minimumSourceSeq,
                $evidence->checkedAt->setTimezone($utc)->format('Y-m-d\TH:i:s.u\Z'),
                $evidence->validUntil->setTimezone($utc)->format('Y-m-d\TH:i:s.u\Z'),
                $evidence->scope,
                $evidence->outcome->value,
                $evidence->digest,
            ]);
            $byKey[$key] ??= $evidence;
        }
        ksort($byKey);

        return array_values($byKey);
    }
}
