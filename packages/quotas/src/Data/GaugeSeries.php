<?php

declare(strict_types=1);

namespace Tariffler\Quotas\Data;

use Tariffler\Core\Data\Ref;
use Tariffler\Quotas\Enums\GaugeMetric;
use Tariffler\Quotas\Storage\UsageStore;

final readonly class GaugeSeries
{
    public string $meterId;

    public function __construct(
        public Ref $series,
        string $meterId,
        public Ref $source,
        public Ref $basis,
        public GaugeMetric $metric = GaugeMetric::TimeWeightedAverage,
    ) {
        $this->meterId = UsageStore::uuid($meterId);
    }
}
