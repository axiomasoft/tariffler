<?php

declare(strict_types=1);

namespace Tariffler\Core\Catalog;

use InvalidArgumentException;
use Tariffler\Core\Contracts\FeatureEvaluator;
use Tariffler\Core\Data\FeatureEvaluation;
use Tariffler\Core\Data\PlanTermView;
use Tariffler\Core\Enums\OverrideAction;
use Tariffler\Core\Enums\OverridePolicy;
use Tariffler\Core\Enums\RuleState;

final class BuiltinFeatureEvaluator implements FeatureEvaluator
{
    public const string ID = 'tariffler.builtin';

    public const string VERSION = '1';

    public function id(): string
    {
        return self::ID;
    }

    public function version(): string
    {
        return self::VERSION;
    }

    public function validate(array $params, string $schemaVersion): void
    {
        if ($schemaVersion !== '1' || $params !== []) {
            throw new InvalidArgumentException('The built-in evaluator requires an empty parameter object at schema version 1.');
        }
    }

    public function evaluate(PlanTermView $term, array $overrides, array $context): FeatureEvaluation
    {
        foreach ($overrides as $override) {
            if (($override['action'] ?? null) === OverrideAction::LocalBlock->value) {
                return new FeatureEvaluation(RuleState::Denied);
            }
        }

        $state = $term->ruleState;
        $limit = $term->limitMinor;
        if ($term->overridePolicy === OverridePolicy::Forbidden) {
            return new FeatureEvaluation($state, $limit);
        }

        // The caller supplies active overrides in precedence order. Use the first permitted replacement.
        if ($term->overridePolicy === OverridePolicy::Allowed) {
            foreach ($overrides as $override) {
                if (($override['action'] ?? null) === OverrideAction::ReplaceRule->value) {
                    $replacement = self::overrideRule($override['value'] ?? null);
                    PlanTermView::validateKind($term->kind, $replacement->ruleState);
                    $state = $replacement->ruleState;
                    $limit = $replacement->limitMinor;

                    break;
                }
            }
        }

        foreach ($overrides as $override) {
            if (($override['action'] ?? null) !== OverrideAction::NarrowLimit->value
                || ! in_array($state, [RuleState::Unlimited, RuleState::Limited], true)) {
                continue;
            }

            $narrowed = self::overrideRule($override['value'] ?? null, RuleState::Limited)->limitMinor;
            if ($narrowed !== null && ($limit === null || strlen($narrowed) < strlen($limit)
                || (strlen($narrowed) === strlen($limit) && strcmp($narrowed, $limit) < 0))) {
                $state = RuleState::Limited;
                $limit = $narrowed;
            }
        }

        return new FeatureEvaluation($state, $limit);
    }

    /** @internal */
    public static function overrideRule(mixed $value, ?RuleState $forcedState = null): FeatureEvaluation
    {
        $state = is_array($value) ? ($value['rule_state'] ?? null) : null;
        $limit = is_array($value) ? ($value['limit_minor'] ?? null) : null;
        $state = $state === null ? $forcedState : (is_string($state) ? RuleState::tryFrom($state) : null);

        if (! is_array($value) || $state === null || ($forcedState !== null && $state !== $forcedState)
            || ($limit !== null && ! is_string($limit)) || array_diff(array_keys($value), ['rule_state', 'limit_minor']) !== []) {
            throw new InvalidArgumentException('Invalid override rule.');
        }

        return new FeatureEvaluation($state, $limit);
    }
}
