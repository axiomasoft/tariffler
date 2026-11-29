<?php

declare(strict_types=1);

namespace Tariffler\Quotas\Enums;

enum GaugeMetric: string
{
    case TimeWeightedAverage = 'time_weighted_avg';
    case Peak = 'peak';
    case Latest = 'latest';
}
