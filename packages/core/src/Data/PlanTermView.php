<?php

declare(strict_types=1);

namespace Tariffler\Core\Data;

use InvalidArgumentException;
use Tariffler\Core\Enums\FeatureKind;
use Tariffler\Core\Enums\OverridePolicy;
use Tariffler\Core\Enums\RuleState;

final readonly class PlanTermView
{
    /** @param array<string, mixed> $params */
    public function __construct(
        public string $id,
        public string $featureKey,
        public string $featureId,
        public int $definitionVersion,
        public FeatureKind $kind,
        public RuleState $ruleState,
        public ?string $limitMinor,
        public OverridePolicy $overridePolicy,
        public string $originVersionId,
        public string $handlerId,
        public string $handlerVersion,
        public string $schemaVersion,
        public array $params = [],
        public ?Ref $meterPolicyRef = null,
    ) {
        self::validateLimit($ruleState, $limitMinor);
    }

    /** @internal */
    public static function validateLimit(RuleState $state, ?string $limitMinor): void
    {
        if ($state === RuleState::Limited
            ? $limitMinor === null || preg_match('/\A(?:0|[1-9][0-9]{0,37})\z/', $limitMinor) !== 1
            : $limitMinor !== null) {
            throw new InvalidArgumentException('The limit must be a canonical numeric(38,0) string for a limited rule.');
        }
    }

    /** @internal */
    public static function validateKind(FeatureKind $kind, RuleState $state): void
    {
        if ($state !== RuleState::Denied && ($kind === FeatureKind::Boolean) !== ($state === RuleState::Enabled)) {
            throw new InvalidArgumentException('Rule state is incompatible with the feature kind.');
        }
    }
}
