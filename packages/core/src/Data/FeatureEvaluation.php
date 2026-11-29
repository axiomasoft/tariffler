<?php

declare(strict_types=1);

namespace Tariffler\Core\Data;

use Tariffler\Core\Enums\RuleState;

final readonly class FeatureEvaluation
{
    /** @param array<string, mixed> $attributes */
    public function __construct(
        public RuleState $ruleState,
        public ?string $limitMinor = null,
        public array $attributes = [],
    ) {
        PlanTermView::validateLimit($ruleState, $limitMinor);
    }
}
