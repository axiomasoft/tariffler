<?php

declare(strict_types=1);

namespace Tariffler\Quotas\Contracts;

use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;
use Tariffler\Quotas\Data\BillableLine;
use Tariffler\Quotas\Data\BillableWindow;
use Tariffler\Quotas\Data\WindowManifest;

#[Spi(kind: SpiKind::Call, since: '1.0')]
interface BillableFeed
{
    /**
     * Use the last window ID as the next cursor. Start a fresh traversal from null
     * to find older windows that received new rows or manifests.
     *
     * @return list<BillableWindow>
     */
    public function listWindows(string $space, ?string $afterId = null, int $limit = 100): array;

    /**
     * The host persists its own last imported outSeq and can replay a page by supplying the same position.
     *
     * @return list<BillableLine>
     */
    public function readAfter(BillableWindow $window, string $position = '0', int $limit = 100): array;

    /** @param array{spaceId: string, outboxId: string} $id A line's composite storage identity. */
    public function readLine(array $id): ?BillableLine;

    public function manifest(BillableWindow $window, int $generation): ?WindowManifest;
}
