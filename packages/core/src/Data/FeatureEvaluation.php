<?php

declare(strict_types=1);

namespace Tariffler\Core\Data;

use Tariffler\Core\Enums\RuleState;

final readonly class FeatureEvaluation
{
    public function __construct(
        public RuleState $ruleState,
        public ?string $limitMinor = null,
    ) {
        PlanTermView::validateLimit($ruleState, $limitMinor);
    }
}
