<?php

declare(strict_types=1);

namespace Tariffler\Core\Data;

use DateTimeImmutable;
use DateTimeZone;
use Tariffler\Core\Enums\DecisionOutcome;

final readonly class DecisionBatch
{
    /** @param array<string, CoverageDecision> $decisions */
    public function __construct(
        public ?int $policyEpoch,
        public DateTimeImmutable $effectiveAt,
        public DateTimeImmutable $knownAt,
        public array $decisions,
    ) {}

    public function get(string $featureKey): ?CoverageDecision
    {
        return $this->decisions[$featureKey] ?? null;
    }

    public function allows(string $featureKey): bool
    {
        $decision = $this->get($featureKey);

        return $decision !== null && $decision->outcome === DecisionOutcome::Allow;
    }

    /**
     * Scalar/JSON-only representation compatible with Laravel 13 cache.serializable_classes = false.
     *
     * @return array{
     *     policy_epoch: ?int,
     *     effective_at: string,
     *     known_at: string,
     *     decisions: array<string, array{
     *         outcome: string,
     *         reason: string,
     *         rule_state: ?string,
     *         limit_minor: ?string,
     *         policy_epoch: ?int,
     *         plan_version_id: ?string,
     *         assignment_id: ?string,
     *         assignment_revision_id: ?string,
     *         term_id: ?string,
     *         origin_version_id: ?string,
     *         funding_mode: ?string,
     *         coverage_selector: ?string,
     *         attributes: array<string, mixed>,
     *         metadata: array<string, mixed>
     *     }>
     * }
     */
    public function toArray(): array
    {
        $utc = new DateTimeZone('UTC');
        $items = [];
        foreach ($this->decisions as $featureKey => $decision) {
            $items[(string) $featureKey] = [
                'outcome' => $decision->outcome->value,
                'reason' => $decision->reason->value,
                'rule_state' => $decision->ruleState?->value,
                'limit_minor' => $decision->limitMinor,
                'policy_epoch' => $decision->policyEpoch,
                'plan_version_id' => $decision->planVersionId,
                'assignment_id' => $decision->assignmentId,
                'assignment_revision_id' => $decision->assignmentRevisionId,
                'term_id' => $decision->termId,
                'origin_version_id' => $decision->originVersionId,
                'funding_mode' => $decision->fundingMode?->value,
                'coverage_selector' => $decision->coverageSelector,
                'attributes' => $decision->attributes,
                'metadata' => $decision->metadata,
            ];
        }

        return [
            'policy_epoch' => $this->policyEpoch,
            'effective_at' => $this->effectiveAt->setTimezone($utc)->format('Y-m-d\TH:i:s.u\Z'),
            'known_at' => $this->knownAt->setTimezone($utc)->format('Y-m-d\TH:i:s.u\Z'),
            'decisions' => $items,
        ];
    }
}
