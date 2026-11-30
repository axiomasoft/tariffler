<?php

declare(strict_types=1);

namespace Tariffler\Core\Data;

use Tariffler\Core\Enums\RuleState;

final readonly class FeatureEvaluation
{
    /** @var array<string, scalar|list<scalar>> */
    public array $attributes;

    /** @param array<array-key, mixed> $attributes */
    public function __construct(
        public RuleState $ruleState,
        public ?string $limitMinor = null,
        array $attributes = [],
    ) {
        $validated = [];
        foreach ($attributes as $key => $value) {
            if (! is_string($key) || $key === '' || (is_array($value) && ! array_is_list($value))) {
                throw new \InvalidArgumentException('Feature attributes require named keys and scalar values or lists.');
            }
            if (is_scalar($value)) {
                $validated[$key] = $value;

                continue;
            }
            if (! is_array($value)) {
                throw new \InvalidArgumentException('Feature attribute values must be scalar or lists of scalars.');
            }
            $list = [];
            foreach ($value as $item) {
                if (! is_scalar($item)) {
                    throw new \InvalidArgumentException('Feature attribute lists must contain scalars.');
                }
                $list[] = $item;
            }
            $validated[$key] = $list;
        }
        $this->attributes = $validated;
        PlanTermView::validateLimit($ruleState, $limitMinor);
    }
}
