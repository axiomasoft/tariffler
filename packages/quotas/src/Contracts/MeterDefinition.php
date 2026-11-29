<?php

declare(strict_types=1);

namespace Tariffler\Quotas\Contracts;

use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;
use Tariffler\Quotas\Enums\MeterAggregation;

#[Spi(kind: SpiKind::Implement, since: '1.0')]
interface MeterDefinition
{
    public function id(): string;

    public function version(): string;

    /** @return array{unit: string, scale: int, aggregation: MeterAggregation, dimension_schema: array<string, mixed>} */
    public function describe(): array;

    /** @param array<string, mixed> $fact */
    public function validate(array $fact): void;

    /**
     * @param  array<string, mixed>  $upperBounds
     * @param  array<string, mixed>  $params
     * @return string Canonical minor units of this meter
     */
    public function estimate(array $upperBounds, array $params): string;

    /**
     * @param  array<string, mixed>  $confirmedBreakdown
     * @param  array<string, mixed>  $params
     * @return string Canonical minor units of this meter
     */
    public function measure(array $confirmedBreakdown, array $params): string;
}
