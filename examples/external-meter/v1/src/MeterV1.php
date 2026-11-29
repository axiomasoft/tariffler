<?php

declare(strict_types=1);

namespace TarifflerExample\DurationMeter;

use InvalidArgumentException;
use Tariffler\Quotas\Contracts\MeterDefinition;
use Tariffler\Quotas\Enums\MeterAggregation;

final class MeterV1 implements MeterDefinition
{
    public function id(): string
    {
        return 'meter';
    }

    public function version(): string
    {
        return '1';
    }

    public function describe(): array
    {
        return ['unit' => 'second', 'scale' => 3, 'aggregation' => MeterAggregation::Additive, 'dimension_schema' => []];
    }

    public function validate(array $fact): void
    {
        $duration = $fact['milliseconds'] ?? null;
        if (! is_string($duration) || preg_match('/\A(?:0|[1-9][0-9]{0,37})\z/', $duration) !== 1) {
            throw new InvalidArgumentException('Expected canonical milliseconds.');
        }
    }

    public function estimate(array $upperBounds, array $params): string
    {
        return $this->measure($upperBounds, $params);
    }

    public function measure(array $confirmedBreakdown, array $params): string
    {
        $this->validate($confirmedBreakdown);

        return $confirmedBreakdown['milliseconds'];
    }
}
