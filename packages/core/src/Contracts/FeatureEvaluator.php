<?php

declare(strict_types=1);

namespace Tariffler\Core\Contracts;

use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;
use Tariffler\Core\Data\FeatureEvaluation;
use Tariffler\Core\Data\PlanTermView;

#[Spi(kind: SpiKind::Implement, since: '1.0')]
interface FeatureEvaluator
{
    public function id(): string;

    public function version(): string;

    /** @param array<string, mixed> $params */
    public function validate(array $params, string $schemaVersion): void;

    /**
     * @param  list<array<string, mixed>>  $overrides
     * @param  array<string, mixed>  $context
     */
    public function evaluate(PlanTermView $term, array $overrides, array $context): FeatureEvaluation;
}
