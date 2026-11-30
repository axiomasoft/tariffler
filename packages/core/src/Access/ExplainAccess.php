<?php

declare(strict_types=1);

namespace Tariffler\Core\Access;

use Illuminate\Database\PostgresConnection;
use Illuminate\Support\Facades\Config;
use Tariffler\Core\Contracts\AuthorityVerifier;
use Tariffler\Core\Data\AccessQuery;
use Tariffler\Core\Data\CoverageDecision;
use Tariffler\Core\Enums\DecisionReason;
use Tariffler\Core\Storage\CatalogStore;
use Tariffler\Core\Storage\CommandJournal;

final readonly class ExplainAccess
{
    /** Host actions for current visibility of the subject, catalog, funding and evidence respectively. */
    public const string ACTION = 'explain';

    public const string DETAILS = 'explain_details';

    public const string FUNDING = 'explain_funding';

    public const string EVIDENCE = 'explain_evidence';

    public function __construct(
        private AuthorityVerifier $verifier,
        private AuthorityHeads $authority,
        private CatalogStore $catalog,
        private DecideAccess $decide,
    ) {}

    public function explain(AccessQuery $query): CoverageDecision
    {
        $viewer = new AccessQuery(
            $query->space, $query->viewer ?? $query->actor, $query->beneficiary, $query->featureKey, $query->serviceContext,
            seller: $query->seller, environment: $query->environment,
        );

        return PolicyView::snapshot($this->catalog, function (PostgresConnection $database) use ($query, $viewer): CoverageDecision {
            $grant = $this->verifier->verify($viewer, self::ACTION);
            $spaceId = $query->space->externalId;
            $reason = AuthorityHeads::binds($grant, $viewer, self::ACTION)
                ? $this->authority->check($database, $spaceId, $grant->evidences, self::ACTION, CommandJournal::now($database))
                : DecisionReason::AuthorityUnavailable;
            if ($reason !== null) {
                return DecideAccess::failure($reason);
            }

            $reasons = [];
            foreach ([self::DETAILS, self::FUNDING, self::EVIDENCE] as $action) {
                $grant = $this->verifier->verify($viewer, $action);
                $reasons[$action] = AuthorityHeads::binds($grant, $viewer, $action)
                    ? $this->authority->check($database, $spaceId, $grant->evidences, $action, CommandJournal::now($database))
                    : DecisionReason::AuthorityUnavailable;
            }

            $trace = array_filter($reasons) === [] ? new CoverageTrace : null;
            $decision = $this->decide->onSnapshot(
                $database, $query, $this->verifier->verify($query, DecideAccess::ACTION),
                DecideAccess::ACTION, Config::boolean('tariffler.authority.require_proof_for_read', true),
                historical: $query->knownAt !== null || $query->knownEpoch !== null,
                trace: $trace,
            );

            return $this->visible($decision, $reasons[self::DETAILS] === null, $reasons[self::FUNDING] === null, $reasons[self::EVIDENCE] === null, $trace);
        });
    }

    private function visible(CoverageDecision $decision, bool $details, bool $funding, bool $evidence, ?CoverageTrace $trace): CoverageDecision
    {
        $metadata = $details ? array_intersect_key($decision->metadata, ['terms_digest' => true]) : [];
        if ($trace !== null && $trace->candidates !== []) {
            $metadata['coverage_candidates'] = $trace->candidates;
        }

        return new CoverageDecision(
            $decision->outcome, $decision->reason,
            planVersionId: $details ? $decision->planVersionId : null,
            assignmentId: $details ? $decision->assignmentId : null,
            assignmentRevisionId: $details ? $decision->assignmentRevisionId : null,
            termId: $details ? $decision->termId : null,
            ruleState: $details ? $decision->ruleState : null,
            limitMinor: $details ? $decision->limitMinor : null,
            policyEpoch: $details ? $decision->policyEpoch : null,
            originVersionId: $details ? $decision->originVersionId : null,
            fundingMode: $funding ? $decision->fundingMode : null,
            coverageSelector: $funding ? $decision->coverageSelector : null,
            scopeRef: $details ? $decision->scopeRef : null,
            includedFunding: $funding ? $decision->includedFunding : null,
            overageFunding: $funding ? $decision->overageFunding : null,
            payerRef: $funding ? $decision->payerRef : null,
            verifiedEvidences: $evidence ? $decision->verifiedEvidences : [],
            metadata: $metadata,
            attributes: $details ? $decision->evaluatedAttributes : [],
            meterPolicyRef: $details ? $decision->meterPolicyRef : null,
            coveragePath: $details ? $decision->coveragePath : [],
        );
    }
}
