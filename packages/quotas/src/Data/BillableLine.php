<?php

declare(strict_types=1);

namespace Tariffler\Quotas\Data;

use Tariffler\Core\Data\Ref;
use Tariffler\Quotas\Storage\UsageStore;

final readonly class BillableLine
{
    public string $spaceId;

    public string $outboxId;

    public string $windowId;

    /**
     * @param  numeric-string  $outSeq
     * @param  numeric-string  $exportRevision
     * @param  numeric-string  $quantity  Full replacement in the original unit.
     * @param  string  $payload  Canonical JSON, including the original commercial mapping.
     */
    public function __construct(
        string $spaceId,
        string $outboxId,
        string $windowId,
        public string $outSeq,
        public string $lineKey,
        public Ref $source,
        public string $factId,
        public string $exportRevision,
        public string $mappingRef,
        public string $quantity,
        public string $payload,
        public string $digest,
    ) {
        $this->spaceId = UsageStore::uuid($spaceId);
        $this->outboxId = UsageStore::uuid($outboxId);
        $this->windowId = UsageStore::uuid($windowId);
    }
}
