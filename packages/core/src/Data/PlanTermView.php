<?php

declare(strict_types=1);

namespace Tariffler\Core\Data;

use Error;
use InvalidArgumentException;
use stdClass;
use Tariffler\Core\Enums\FeatureKind;
use Tariffler\Core\Enums\OverridePolicy;
use Tariffler\Core\Enums\RuleState;

/** @property-read array<string, mixed> $params */
final readonly class PlanTermView
{
    /** @var array<string, mixed> */
    private array $parameterSnapshot;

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
        array $params = [],
        public ?Ref $meterPolicyRef = null,
    ) {
        self::validateLimit($ruleState, $limitMinor);
        $this->parameterSnapshot = self::snapshot($params);
    }

    /** @return array<string, mixed> */
    public function __get(string $name): array
    {
        if ($name !== 'params') {
            throw new Error('Undefined property '.self::class.'::$'.$name);
        }

        return self::restore($this->parameterSnapshot);
    }

    public function __isset(string $name): bool
    {
        return $name === 'params';
    }

    /**
     * Store containers with their original shape so the snapshot holds no mutable objects.
     *
     * @template TKey of array-key
     *
     * @param  array<TKey, mixed>  $values
     * @return array<TKey, mixed>
     */
    private static function snapshot(array $values, int $depth = 0): array
    {
        if ($depth >= 512) {
            throw new InvalidArgumentException('Term parameters exceed the maximum JSON nesting depth.');
        }

        $snapshot = [];
        foreach ($values as $key => $value) {
            $snapshot[$key] = match (true) {
                $value instanceof stdClass => [true, self::snapshot((array) $value, $depth + 1)],
                is_array($value) => [false, self::snapshot($value, $depth + 1)],
                is_scalar($value), $value === null, $value instanceof Ref => $value,
                default => throw new InvalidArgumentException('Term parameters must be representable as JSON.'),
            };
        }

        return $snapshot;
    }

    /**
     * @template TKey of array-key
     *
     * @param  array<TKey, mixed>  $snapshot
     * @return array<TKey, mixed>
     */
    private static function restore(array $snapshot): array
    {
        foreach ($snapshot as $key => $value) {
            if (is_array($value)) {
                /** @var array{bool, array<array-key, mixed>} $value */
                [$isObject, $members] = $value;
                $members = self::restore($members);
                $snapshot[$key] = $isObject ? (object) $members : $members;
            }
        }

        return $snapshot;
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
