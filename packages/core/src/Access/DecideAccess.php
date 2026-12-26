<?php

declare(strict_types=1);

namespace Tariffler\Core\Access;

use DateTimeImmutable;
use Illuminate\Database\PostgresConnection;
use Illuminate\Support\Facades\Config;
use InvalidArgumentException;
use LogicException;
use Packman\Plugins\Exceptions\Graph\MissingExtensionException;
use Tariffler\Core\Contracts\AuthorityVerifier;
use Tariffler\Core\Contracts\FeatureEvaluator;
use Tariffler\Core\Data\AccessBatchQuery;
use Tariffler\Core\Data\AccessQuery;
use Tariffler\Core\Data\AuthorityEvidence;
use Tariffler\Core\Data\AuthorityProof;
use Tariffler\Core\Data\CoverageCandidate;
use Tariffler\Core\Data\CoverageDecision;
use Tariffler\Core\Data\DecisionBatch;
use Tariffler\Core\Data\PlanTermView;
use Tariffler\Core\Data\SubjectRef;
use Tariffler\Core\Database\CentralConnection;
use Tariffler\Core\Enums\DecisionOutcome;
use Tariffler\Core\Enums\DecisionReason;
use Tariffler\Core\Enums\FundingMode;
use Tariffler\Core\Enums\RuleState;
use Tariffler\Core\Storage\CatalogStore;
use Tariffler\Core\Storage\CommandJournal;
use Tariffler\Core\Storage\HandlerRegistry;

final readonly class DecideAccess
{
    public const string ACTION = 'decide';

    public function __construct(
        private AuthorityVerifier $verifier,
        private AuthorityHeads $authority,
        private CatalogStore $catalog,
        private ResolveCoverage $coverage,
        private HandlerRegistry $handlers,
    ) {}

    public function decide(AccessQuery $query): CoverageDecision
    {
        $proof = $this->readProof($query);

        return PolicyView::snapshot($this->catalog, fn (PostgresConnection $database): CoverageDecision => $this->onSnapshot(
            $database, $query, $proof,
            self::ACTION, Config::boolean('tariffler.authority.require_proof_for_read', true),
        ));
    }

    /**
     * Compile access decisions for multiple features in a single REPEATABLE READ snapshot.
     *
     * @param  list<string>  $featureKeys
     * @param  array<string, mixed>  $context
     */
    public function decideMany(SubjectRef|AccessBatchQuery $subject, array $featureKeys = [], array $context = []): DecisionBatch
    {
        if ($subject instanceof AccessBatchQuery) {
            $featureKeys = $subject->featureKeys;
            $context = ['service_context' => $subject->serviceContext, 'effective_at' => $subject->effectiveAt,
                'known_at' => $subject->knownAt, 'known_epoch' => $subject->knownEpoch, 'coverage_path' => $subject->coveragePath];
            $subject = new SubjectRef($subject->space, $subject->beneficiary, $subject->actor, $subject->viewer, $subject->seller, $subject->environment);
        }
        $serviceContext = self::contextString($context, 'service_context', 'serviceContext');
        $effectiveAt = self::contextDateTime($context, 'effective_at', 'effectiveAt');
        $knownAt = self::contextDateTime($context, 'known_at', 'knownAt');
        $knownEpoch = self::contextInt($context, 'known_epoch', 'knownEpoch');
        $coveragePath = self::contextString($context, 'coverage_path', 'coveragePath');

        $uniqueKeys = [];
        foreach ($featureKeys as $featureKey) {
            if ($featureKey === '') {
                throw new InvalidArgumentException('Batch feature keys must be non-empty strings.');
            }
            $uniqueKeys[$featureKey] = $featureKey;
        }
        $keys = array_values($uniqueKeys);
        $anchor = $subject->toAccessQuery(
            $keys[0] ?? '__batch__',
            $serviceContext,
            $effectiveAt,
            $knownAt,
            $knownEpoch,
            $coveragePath,
        );
        $queries = [];
        foreach ($keys as $key) {
            $queries[] = $subject->toAccessQuery($key, $serviceContext, $effectiveAt, $knownAt, $knownEpoch, $coveragePath);
        }
        $proof = $queries === [] ? null : $this->readProof($anchor);
        $required = Config::boolean('tariffler.authority.require_proof_for_read', true);

        return PolicyView::snapshot($this->catalog, function (PostgresConnection $database) use ($anchor, $queries, $proof, $required, $effectiveAt, $knownAt): DecisionBatch {
            $epoch = PolicyView::spaceEpoch($database, $anchor);
            $now = CommandJournal::now($database);
            $policy = $epoch === null ? null : PolicyView::at($database, $this->catalog, $anchor, $epoch, $now);

            $decisions = [];
            $authorityChecked = false;
            $authorityFailure = null;
            foreach ($queries as $query) {
                $key = $query->featureKey;
                if ($proof === null || ! AuthorityHeads::binds($proof, $query, self::ACTION)) {
                    $decisions[$key] = self::failure(DecisionReason::AuthorityUnavailable);

                    continue;
                }
                if ($epoch === null) {
                    $decisions[$key] = self::failure(DecisionReason::AuthorityUnavailable);

                    continue;
                }
                if (! $authorityChecked) {
                    $authorityFailure = $this->authority->check($database, $query->space->externalId, $proof->evidences, self::ACTION, $now, $required);
                    $authorityChecked = true;
                }
                if ($authorityFailure !== null) {
                    $decisions[$key] = self::failure($authorityFailure);

                    continue;
                }
                if ($policy === null) {
                    $decisions[$key] = self::failure(DecisionReason::HistoryUnavailable);

                    continue;
                }
                $decisions[$key] = $this->evaluateOnPolicy(
                    $database,
                    $query,
                    $proof,
                    $policy,
                    self::ACTION,
                    $required,
                    lock: false,
                    operationKey: null,
                    historical: $query->knownEpoch !== null || $query->knownAt !== null,
                    trace: null,
                );
            }

            return new DecisionBatch(
                $policy === null ? $epoch : $policy->knownEpoch,
                $policy === null ? ($effectiveAt ?? $now) : $policy->effectiveAt,
                $policy === null ? ($knownAt ?? $now) : $policy->knownAt,
                $decisions,
            );
        });
    }

    private function readProof(AccessQuery $query): AuthorityProof
    {
        if ($this->catalog->connection()->transactionLevel() !== 0 || CentralConnection::database(direct: true)->transactionLevel() !== 0) {
            throw new LogicException('Public access reads require an independent transaction.');
        }

        return $this->verifier->verify($query, self::ACTION);
    }

    /**
     * Evaluate current policy on the caller's connection and hold the fence until its outer commit.
     * The host obtains the proof for this action and operation key before starting that transaction.
     */
    public function decideInTransaction(
        PostgresConnection $database,
        AccessQuery $query,
        AuthorityProof $proof,
        string $action,
        string $operationKey,
    ): CoverageDecision {
        if ($database->transactionLevel() === 0 || $operationKey === '' || $query->knownAt !== null || $query->knownEpoch !== null) {
            throw new LogicException('A fenced decision requires an active transaction, current knowledge and an operation key.');
        }

        return $this->onSnapshot($database, $query, $proof, $action, required: true, lock: true, operationKey: $operationKey);
    }

    /** @internal */
    public function onSnapshot(
        PostgresConnection $database,
        AccessQuery $query,
        AuthorityProof $proof,
        string $action,
        bool $required,
        bool $lock = false,
        ?string $operationKey = null,
        bool $historical = false,
        ?CoverageTrace $trace = null,
    ): CoverageDecision {
        if (! AuthorityHeads::binds($proof, $query, $action, $operationKey)) {
            return self::failure($historical ? DecisionReason::HistoryUnavailable : DecisionReason::AuthorityUnavailable);
        }
        $epoch = PolicyView::spaceEpoch($database, $query, $lock);
        if ($epoch === null) {
            return self::failure(DecisionReason::AuthorityUnavailable);
        }

        $now = CommandJournal::now($database);
        if (! $historical) {
            $failure = $this->authority->check($database, $query->space->externalId, $proof->evidences, $action, $now, $required);
            if ($failure !== null) {
                return self::failure($failure);
            }
        }
        $policy = PolicyView::at($database, $this->catalog, $query, $epoch, $now);
        if ($policy === null) {
            return self::failure(DecisionReason::HistoryUnavailable);
        }

        return $this->evaluateOnPolicy($database, $query, $proof, $policy, $action, $required, $lock, $operationKey, $historical || $query->knownEpoch !== null || $query->knownAt !== null, $trace);
    }

    private function evaluateOnPolicy(
        PostgresConnection $database,
        AccessQuery $query,
        AuthorityProof $proof,
        PolicyView $policy,
        string $action,
        bool $required,
        bool $lock,
        ?string $operationKey,
        bool $historical,
        ?CoverageTrace $trace,
    ): CoverageDecision {

        $authorityAt = $historical ? $policy->knownAt : $policy->now;
        $historyEpoch = $historical ? $policy->knownEpoch : null;
        if ($historical) {
            $failure = $this->authority->check(
                $database, $policy->spaceId, $proof->evidences, $action, $authorityAt, $required, historicalEpoch: $historyEpoch,
            );
            if ($failure !== null) {
                $reason = $failure === DecisionReason::AuthorityUnavailable && $proof->evidences === []
                    ? DecisionReason::HistoryUnavailable : $failure;

                return self::failure($reason);
            }
        }
        if ($policy->requiresContext($query)) {
            return self::failure(DecisionReason::ContextRequired, $policy->knownEpoch);
        }

        $candidate = $this->coverage->resolve($query, $proof, $policy, $trace);
        if ($candidate instanceof DecisionReason) {
            return self::failure($candidate, $policy->knownEpoch);
        }
        if ($candidate === null) {
            return self::failure(DecisionReason::NoRule, $policy->knownEpoch);
        }

        $evidences = [...$proof->evidences, ...$candidate->evidences];
        if ($lock || $candidate->evidences !== []) {
            $failure = $this->authority->check(
                $database, $policy->spaceId, $evidences, $action, $authorityAt,
                $required, $lock, $historyEpoch,
            );
            if ($failure !== null) {
                return self::failure($failure);
            }
        }

        return $this->evaluate($query, $policy, $candidate, $evidences, $historical);
    }

    /**
     * Pure, side-effect-free decision assembly from pre-resolved inputs.
     * Accesses no database connection, system clock, container, or handler registry.
     *
     * @param  list<array<string, mixed>>  $overrides
     * @param  list<AuthorityEvidence>  $evidences
     */
    public static function evaluatePure(
        CoverageCandidate $candidate,
        ?PlanTermView $term,
        ?FeatureEvaluator $evaluator,
        array $overrides,
        ?string $serviceContext,
        ?string $versionDigest,
        int $knownEpoch,
        array $evidences,
        bool $historical,
        bool $termRequiresContext = false,
    ): CoverageDecision {
        if ($historical && $versionDigest === null) {
            return self::failure(DecisionReason::HistoryUnavailable);
        }
        $evaluation = null;
        $reason = DecisionReason::NoRule;
        $outcome = DecisionOutcome::Deny;

        if ($term !== null) {
            if ($serviceContext === null && $termRequiresContext) {
                return self::failure(DecisionReason::ContextRequired, $knownEpoch);
            }
            if ($evaluator === null) {
                return self::failure(DecisionReason::HistoryUnavailable);
            }
            $evaluation = $evaluator->evaluate($term, $overrides, [
                'service_context' => $serviceContext,
            ]);
            if ($evaluation->ruleState === RuleState::Denied) {
                $reason = DecisionReason::RuleDenied;
            } else {
                $outcome = DecisionOutcome::Allow;
                $reason = match ($candidate->fundingMode) {
                    FundingMode::SelfPay => DecisionReason::SelfPay,
                    FundingMode::Delegated => DecisionReason::Delegated,
                    default => DecisionReason::Allowed,
                };
            }
        }

        $metadata = ['terms_digest' => $versionDigest];
        $attributes = $evaluation === null ? [] : $evaluation->attributes;
        if ($attributes !== []) {
            $metadata['attributes'] = $attributes;
        }

        return new CoverageDecision(
            $outcome, $reason, $candidate->planVersionId, $candidate->assignmentId, $candidate->assignmentRevisionId,
            $term?->id, $evaluation?->ruleState, $evaluation?->limitMinor, $knownEpoch, $term?->originVersionId,
            $candidate->fundingMode, $candidate->coverageSelector, $candidate->scopeRef,
            $candidate->includedFunding, $candidate->overageFunding, $candidate->payerRef, $evidences,
            metadata: $metadata,
            attributes: $attributes,
            meterPolicyRef: $term?->meterPolicyRef?->key(),
            coveragePath: $candidate->coveragePath,
        );
    }

    /** @param list<AuthorityEvidence> $evidences */
    private function evaluate(AccessQuery $query, PolicyView $policy, CoverageCandidate $candidate, array $evidences, bool $historical): CoverageDecision
    {
        $term = $policy->term($candidate->planVersionId, $query->featureKey);
        $versionDigest = $policy->versionDigest($candidate->planVersionId);
        if ($historical && $versionDigest === null) {
            return self::failure(DecisionReason::HistoryUnavailable);
        }

        $termRequiresContext = false;
        $overrides = [];
        $evaluator = null;
        if ($term !== null) {
            $termRequiresContext = $policy->termRequiresContext($term);
            if ($query->serviceContext === null && $termRequiresContext) {
                return self::failure(DecisionReason::ContextRequired, $policy->knownEpoch);
            }
            $overrides = $policy->overrides($query, $candidate, $term);
            try {
                $evaluator = $this->handlers->resolve(FeatureEvaluator::class, $term->handlerId, $term->handlerVersion);
            } catch (MissingExtensionException $exception) {
                if (! $historical) {
                    throw $exception;
                }

                return self::failure(DecisionReason::HistoryUnavailable);
            }
        }

        return self::evaluatePure(
            $candidate,
            $term,
            $evaluator,
            $overrides,
            $query->serviceContext,
            $versionDigest,
            $policy->knownEpoch,
            $evidences,
            $historical,
            $termRequiresContext,
        );
    }

    /** @param array<string, mixed> $context */
    private static function contextString(array $context, string $snake, string $camel): ?string
    {
        $value = $context[$snake] ?? $context[$camel] ?? null;
        if ($value !== null && ! is_string($value)) {
            throw new InvalidArgumentException("Context key [$snake] must be a string or null.");
        }

        return $value;
    }

    /** @param array<string, mixed> $context */
    private static function contextDateTime(array $context, string $snake, string $camel): ?DateTimeImmutable
    {
        $value = $context[$snake] ?? $context[$camel] ?? null;
        if ($value !== null && ! $value instanceof DateTimeImmutable) {
            throw new InvalidArgumentException("Context key [$snake] must be a DateTimeImmutable or null.");
        }

        return $value;
    }

    /** @param array<string, mixed> $context */
    private static function contextInt(array $context, string $snake, string $camel): ?int
    {
        $value = $context[$snake] ?? $context[$camel] ?? null;
        if ($value !== null && ! is_int($value)) {
            throw new InvalidArgumentException("Context key [$snake] must be an integer or null.");
        }

        return $value;
    }

    /** @internal */
    public static function failure(DecisionReason $reason, ?int $epoch = null): CoverageDecision
    {
        $outcome = match ($reason) {
            DecisionReason::AuthorityRevoked, DecisionReason::LocalBlock, DecisionReason::NoRule, DecisionReason::RuleDenied => DecisionOutcome::Deny,
            default => DecisionOutcome::Unresolved,
        };

        return new CoverageDecision($outcome, $reason, policyEpoch: $epoch);
    }
}
