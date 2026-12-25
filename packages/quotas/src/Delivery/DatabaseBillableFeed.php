<?php

declare(strict_types=1);

namespace Tariffler\Quotas\Delivery;

use Closure;
use Illuminate\Database\PostgresConnection;
use InvalidArgumentException;
use LogicException;
use stdClass;
use Tariffler\Quotas\Contracts\BillableFeed;
use Tariffler\Quotas\Contracts\BillableFeedV2;
use Tariffler\Quotas\Contracts\DeliveryEvidence;
use Tariffler\Quotas\Contracts\FeedAccessDenied;
use Tariffler\Quotas\Contracts\FeedScopeAuthorizer;
use Tariffler\Quotas\Data\BillableLine;
use Tariffler\Quotas\Data\BillableWindow;
use Tariffler\Quotas\Data\FeedAcknowledgementRequest;
use Tariffler\Quotas\Data\FeedAcknowledgementResult;
use Tariffler\Quotas\Data\FeedBoundary;
use Tariffler\Quotas\Data\FeedPage;
use Tariffler\Quotas\Data\FeedPosition;
use Tariffler\Quotas\Data\FeedScope;
use Tariffler\Quotas\Data\WindowManifest;
use Tariffler\Quotas\Enums\FeedPositionStatus;
use Tariffler\Quotas\Funding\MinorUnits;
use Tariffler\Quotas\Storage\StreamStore;
use Tariffler\Quotas\Storage\UsageStore;

/**
 * @phpstan-import-type Window from UsageStore
 * @phpstan-import-type LineRow from StreamStore
 * @phpstan-import-type ManifestRow from StreamStore
 */
final readonly class DatabaseBillableFeed implements BillableFeed, BillableFeedV2
{
    public function __construct(
        private StreamStore $store,
        private ?FeedScopeAuthorizer $authorizer = null,
        private ?DeliveryEvidence $evidence = null,
    ) {}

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

    public function manifest(BillableWindow|FeedScope $windowOrScope, int|string $generationOrWindowId, ?int $generation = null): ?WindowManifest
    {
        if ($windowOrScope instanceof FeedScope) {
            if (! is_string($generationOrWindowId) || $generation === null) {
                throw new InvalidArgumentException('BillableFeedV2::manifest requires a FeedScope, windowId, and positive generation.');
            }
            if ($generation < 1) {
                throw new InvalidArgumentException('A manifest generation must be positive.');
            }
            $this->authorizer?->authorize($windowOrScope);
            $windowId = UsageStore::uuid($generationOrWindowId);

            return $this->readSnapshot(function (PostgresConnection $db) use ($windowOrScope, $windowId, $generation): ?WindowManifest {
                $this->loadAuthorizedWindow($db, $windowOrScope, $windowId);
                /** @var ManifestRow|null $row */
                $row = $this->store->table($db, 'trf_window_manifests', $windowOrScope->spaceId)
                    ->where(['window_id' => $windowId, 'generation' => $generation])->first();

                return $row === null ? null : StreamStore::manifest($row);
            });
        }

        if (! is_int($generationOrWindowId)) {
            throw new InvalidArgumentException('BillableFeed::manifest requires a BillableWindow and integer generation.');
        }

        /** @var ManifestRow|null $row */
        $row = $this->store->table($this->store->primary(), 'trf_window_manifests', $windowOrScope->spaceId)
            ->where(['window_id' => $windowOrScope->id, 'generation' => $generationOrWindowId])->first();

        return $row === null ? null : StreamStore::manifest($row);
    }

    public function openWindow(FeedScope $scope, string $windowId): FeedBoundary
    {
        $this->authorizer?->authorize($scope);
        $windowId = UsageStore::uuid($windowId);

        return $this->readSnapshot(function (PostgresConnection $db) use ($scope, $windowId): FeedBoundary {
            $window = $this->loadAuthorizedWindow($db, $scope, $windowId);

            return new FeedBoundary(
                $window,
                $scope->digest(),
                $window->outThrough,
                $window->generation,
                $window->status,
            );
        });
    }

    public function position(FeedScope $scope, FeedBoundary $boundary): FeedPosition
    {
        $this->authorizer?->authorize($scope);
        $boundary->assertScope($scope);

        return $this->readSnapshot(function (PostgresConnection $db) use ($scope, $boundary): FeedPosition {
            $this->loadAuthorizedWindow($db, $scope, $boundary->window->id);

            if ($boundary->outThrough === '0') {
                return new FeedPosition($boundary, '0', FeedPositionStatus::Continuous);
            }

            /** @var iterable<LineRow> $rows */
            $rows = $this->store->table($db, 'trf_outbox', $scope->spaceId)
                ->where('window_id', $boundary->window->id)
                ->where('out_seq', '<=', $boundary->outThrough)
                ->orderBy('out_seq')
                ->cursor();

            $expected = '1';
            $physicalPrefix = '0';
            /** @var numeric-string|null $physicalGapAt */
            $physicalGapAt = null;
            /** @var list<array{numeric-string, string}> $prefixPairs */
            $prefixPairs = [];

            foreach ($rows as $row) {
                if ($row->out_seq !== $expected) {
                    $physicalGapAt = $expected;
                    break;
                }
                if (! hash_equals($row->digest, hash('sha256', StreamStore::line($row)->payload))) {
                    return new FeedPosition(
                        $boundary,
                        $physicalPrefix,
                        FeedPositionStatus::Conflict,
                        $expected,
                        true,
                        'outbox_digest_mismatch',
                    );
                }
                $prefixPairs[] = [$row->out_seq, $row->digest];
                $physicalPrefix = $expected;
                $expected = bcadd($expected, '1', 0);
            }

            if ($physicalGapAt === null && $physicalPrefix !== $boundary->outThrough) {
                $physicalGapAt = $expected;
            }

            $ack = $this->evidence?->acknowledged($boundary->window, $boundary->outThrough);
            if ($ack === null) {
                if ($physicalGapAt === '1') {
                    return new FeedPosition($boundary, '0', FeedPositionStatus::PhysicalGap, '1', true, 'outbox_gap');
                }

                return new FeedPosition($boundary, '0', FeedPositionStatus::MissingReceipt, '1', true, 'delivery_ack_missing');
            }

            if ($ack->hasConflicts || bccomp($ack->count, $boundary->outThrough, 0) > 0) {
                $confirmed = MinorUnits::min($ack->count, $physicalPrefix);
                if ($confirmed === $boundary->outThrough) {
                    $confirmed = bcsub($boundary->outThrough, '1', 0);
                }

                return new FeedPosition(
                    $boundary,
                    $confirmed,
                    FeedPositionStatus::Conflict,
                    bcadd($confirmed, '1', 0),
                    true,
                    'delivery_conflict',
                );
            }

            $confirmed = MinorUnits::min($ack->count, $physicalPrefix);
            if ($ack->count === $confirmed && $confirmed !== '0') {
                $expectedDigest = DeliveryDigest::pairs($prefixPairs);
                if ($ack->count !== $physicalPrefix) {
                    $subset = [];
                    foreach ($prefixPairs as $pair) {
                        $subset[] = $pair;
                        if ($pair[0] === $confirmed) {
                            break;
                        }
                    }
                    $expectedDigest = DeliveryDigest::pairs($subset);
                }
                if ($ack->digest === null || ! hash_equals($expectedDigest, $ack->digest)) {
                    return new FeedPosition(
                        $boundary,
                        '0',
                        FeedPositionStatus::Conflict,
                        '1',
                        true,
                        'delivery_ack_digest_mismatch',
                    );
                }
            }

            if ($physicalGapAt !== null && bccomp(bcadd($confirmed, '1', 0), $physicalGapAt, 0) === 0) {
                return new FeedPosition($boundary, $confirmed, FeedPositionStatus::PhysicalGap, $physicalGapAt, true, 'outbox_gap');
            }

            if ($confirmed === $boundary->outThrough && $physicalGapAt === null) {
                return new FeedPosition($boundary, $confirmed, FeedPositionStatus::Continuous);
            }

            return new FeedPosition(
                $boundary,
                $confirmed,
                FeedPositionStatus::MissingReceipt,
                bcadd($confirmed, '1', 0),
                true,
                'delivery_ack_missing',
            );
        });
    }

    public function readPage(FeedScope $scope, FeedBoundary $boundary, string $after = '0', int $limit = self::MAX_PAGE_LIMIT): FeedPage
    {
        $this->authorizer?->authorize($scope);
        $boundary->assertScope($scope);
        $after = MinorUnits::validate($after);
        if (bccomp($after, $boundary->outThrough, 0) > 0) {
            throw new InvalidArgumentException('Page cursor after cannot exceed boundary outThrough.');
        }
        self::validateLimit($limit, self::MAX_PAGE_LIMIT);

        return $this->readSnapshot(function (PostgresConnection $db) use ($scope, $boundary, $after, $limit): FeedPage {
            $this->loadAuthorizedWindow($db, $scope, $boundary->window->id);

            if ($after === $boundary->outThrough) {
                return new FeedPage($boundary, $after, [], $after, false);
            }

            /** @var list<LineRow> $rows */
            $rows = $this->store->table($db, 'trf_outbox', $scope->spaceId)
                ->where('window_id', $boundary->window->id)
                ->where('out_seq', '>', $after)
                ->where('out_seq', '<=', $boundary->outThrough)
                ->orderBy('out_seq')
                ->limit($limit + 1)
                ->get()
                ->all();

            $lines = [];
            $expected = bcadd($after, '1', 0);
            $lastSeq = $after;

            foreach ($rows as $row) {
                if ($row->out_seq !== $expected) {
                    return new FeedPage($boundary, $after, $lines, $lastSeq, false, $expected);
                }
                if (count($lines) === $limit) {
                    return new FeedPage($boundary, $after, $lines, $lastSeq, true);
                }
                $lines[] = StreamStore::line($row);
                $lastSeq = $row->out_seq;
                $expected = bcadd($expected, '1', 0);
            }

            if (bccomp($lastSeq, $boundary->outThrough, 0) < 0) {
                return new FeedPage($boundary, $after, $lines, $lastSeq, false, $expected);
            }

            return new FeedPage($boundary, $after, $lines, $lastSeq, false);
        });
    }

    public function acknowledge(FeedScope $scope, FeedBoundary $boundary, FeedAcknowledgementRequest $request): FeedAcknowledgementResult
    {
        $this->authorizer?->authorize($scope);
        $boundary->assertScope($scope);

        throw new LogicException('Durable owner-side delivery acknowledgements are implemented in Q12.');
    }

    private function loadAuthorizedWindow(PostgresConnection $db, FeedScope $scope, string $windowId): BillableWindow
    {
        $through = $this->store->table($db, 'trf_outbox_sequences', $scope->spaceId)
            ->select('out_through')
            ->whereColumn('window_id', 'trf_stream_windows.id');
        /** @var Window|null $row */
        $row = $this->store->table($db, 'trf_stream_windows', $scope->spaceId)
            ->where('id', $windowId)
            ->select('trf_stream_windows.*')
            ->addSelect(['out_through' => $through])
            ->first();
        if ($row === null) {
            throw new FeedAccessDenied('window_out_of_scope');
        }
        $window = StreamStore::window($row, $row->out_through ?? '0');
        $scope->assertMatchesWindow($window);

        return $window;
    }

    /**
     * @template T
     *
     * @param  Closure(PostgresConnection): T  $read
     * @return T
     */
    private function readSnapshot(Closure $read): mixed
    {
        $db = $this->store->primary();

        return $db->transaction(static function () use ($db, $read): mixed {
            $db->statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ READ ONLY');

            return $read($db);
        });
    }

    private static function validateLimit(int $limit, ?int $max = null): void
    {
        if ($limit < 1 || ($max !== null && $limit > $max)) {
            throw new InvalidArgumentException('A feed page limit must be positive'.($max !== null ? " and at most {$max}." : '.'));
        }
    }
}
