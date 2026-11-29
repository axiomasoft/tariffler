<?php

declare(strict_types=1);

namespace Tariffler\Quotas\Data;

use Tariffler\Quotas\Storage\UsageStore;

final readonly class WindowManifest
{
    public string $spaceId;

    public string $windowId;

    /**
     * @param  numeric-string  $billsCount  Number of effective exported lines, including zero replacements.
     * @param  numeric-string  $outThrough
     * @param  string  $payload  Canonical JSON with window identity, source ranges, watermarks and output commitments.
     */
    public function __construct(
        string $spaceId,
        string $windowId,
        public int $generation,
        public ?string $priorDigest,
        public bool $zeroBillable,
        public string $billsCount,
        public string $outThrough,
        public string $effectiveRevisionsDigest,
        public string $payload,
        public string $digest,
    ) {
        $this->spaceId = UsageStore::uuid($spaceId);
        $this->windowId = UsageStore::uuid($windowId);
    }
}
