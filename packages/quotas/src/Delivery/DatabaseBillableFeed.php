<?php

declare(strict_types=1);

namespace Tariffler\Quotas\Delivery;

use InvalidArgumentException;
use stdClass;
use Tariffler\Quotas\Contracts\BillableFeed;
use Tariffler\Quotas\Data\BillableLine;
use Tariffler\Quotas\Data\BillableWindow;
use Tariffler\Quotas\Data\WindowManifest;
use Tariffler\Quotas\Funding\MinorUnits;
use Tariffler\Quotas\Storage\StreamStore;
use Tariffler\Quotas\Storage\UsageStore;

/**
 * @phpstan-import-type Window from UsageStore
 * @phpstan-import-type LineRow from StreamStore
 * @phpstan-import-type ManifestRow from StreamStore
 */
final readonly class DatabaseBillableFeed implements BillableFeed
{
    public function __construct(private StreamStore $store) {}

    public function listWindows(string $space, ?string $afterId = null, int $limit = 100): array
    {
        self::validateLimit($limit);
        $db = $this->store->primary();
        $space = UsageStore::uuid($space);
        $through = $this->store->table($db, 'trf_outbox_sequences', $space)->select('out_through')
            ->whereColumn('window_id', 'trf_stream_windows.id');
        $windows = $this->store->table($db, 'trf_stream_windows', $space)
            ->select('trf_stream_windows.*')->addSelect(['out_through' => $through]);
        if ($afterId !== null) {
            $windows->where('id', '>', UsageStore::uuid($afterId));
        }
        /** @var list<Window> $rows */
        $rows = $windows->orderBy('id')->limit($limit)->get()->all();

        return array_map(static fn (stdClass $row): BillableWindow => StreamStore::window($row, $row->out_through ?? '0'), $rows);
    }

    public function readAfter(BillableWindow $window, string $position = '0', int $limit = 100): array
    {
        $position = MinorUnits::validate($position);
        self::validateLimit($limit);
        /** @var list<LineRow> $rows */
        $rows = $this->store->table($this->store->primary(), 'trf_outbox', $window->spaceId)
            ->where('window_id', $window->id)->where('out_seq', '>', $position)->orderBy('out_seq')->limit($limit)->get()->all();

        return array_map(StreamStore::line(...), $rows);
    }

    public function readLine(array $id): ?BillableLine
    {
        /** @var LineRow|null $row */
        $row = $this->store->table($this->store->primary(), 'trf_outbox', UsageStore::uuid($id['spaceId']))
            ->where('id', UsageStore::uuid($id['outboxId']))->first();

        return $row === null ? null : StreamStore::line($row);
    }

    public function manifest(BillableWindow $window, int $generation): ?WindowManifest
    {
        /** @var ManifestRow|null $row */
        $row = $this->store->table($this->store->primary(), 'trf_window_manifests', $window->spaceId)
            ->where(['window_id' => $window->id, 'generation' => $generation])->first();

        return $row === null ? null : StreamStore::manifest($row);
    }

    private static function validateLimit(int $limit): void
    {
        if ($limit < 1) {
            throw new InvalidArgumentException('A feed page limit must be positive.');
        }
    }
}
