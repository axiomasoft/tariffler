<?php

declare(strict_types=1);

namespace Tariffler\Quotas\Data;

use DateTimeImmutable;
use Tariffler\Core\Data\Ref;
use Tariffler\Quotas\Storage\UsageStore;

final readonly class BillableWindow
{
    public string $spaceId;

    public string $id;

    /** @param numeric-string $outThrough */
    public function __construct(
        string $spaceId,
        string $id,
        public string $exportPartition,
        public string $periodRef,
        public DateTimeImmutable $startsAt,
        public DateTimeImmutable $endsAt,
        public string $status,
        public int $generation,
        public string $outThrough,
        public ?Ref $seller,
        public ?string $environment,
        public ?Ref $billiumSource,
    ) {
        $this->spaceId = UsageStore::uuid($spaceId);
        $this->id = UsageStore::uuid($id);
    }
}
