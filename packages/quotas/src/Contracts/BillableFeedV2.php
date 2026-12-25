<?php

declare(strict_types=1);

namespace Tariffler\Quotas\Contracts;

use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;
use Tariffler\Quotas\Data\FeedAcknowledgementRequest;
use Tariffler\Quotas\Data\FeedAcknowledgementResult;
use Tariffler\Quotas\Data\FeedBoundary;
use Tariffler\Quotas\Data\FeedPage;
use Tariffler\Quotas\Data\FeedPosition;
use Tariffler\Quotas\Data\FeedScope;
use Tariffler\Quotas\Data\WindowManifest;

/**
 * Version 2 bounded feed contract with explicit scope authorization,
 * fixed read boundaries, contiguous confirmation tracking, and single-write receipts.
 * Preserves BillableFeed (1.0) untouched for existing implementors and readers.
 */
#[Spi(kind: SpiKind::Call, since: '2.0')]
interface BillableFeedV2
{
    public const string SCHEMA = 'tariffler.billable-feed.v2';

    public const int MAX_PAGE_LIMIT = 100;

    /**
     * Capture a consistent read boundary for the window from trf_stream_windows and trf_outbox_sequences.
     * Throws FeedAccessDenied if the scope is unauthorized or does not own the window.
     */
    public function openWindow(FeedScope $scope, string $windowId): FeedBoundary;

    /**
     * Return the highest contiguous confirmed outSeq within boundary.outThrough for the scope.
     * Empty delivery starts at '0' (Continuous). Missing receipts, physical gaps, and conflicts block sealing.
     * Never mutates delivery receipts.
     */
    public function position(FeedScope $scope, FeedBoundary $boundary): FeedPosition;

    /**
     * Read lines strictly within (after, boundary.outThrough] in ascending outSeq order.
     * Stops before any physical sequence gap and reports gapAtSeq instead of skipping it.
     * Never mutates delivery receipts.
     */
    public function readPage(FeedScope $scope, FeedBoundary $boundary, string $after = '0', int $limit = self::MAX_PAGE_LIMIT): FeedPage;

    /**
     * Record a recipient delivery receipt once inside the owner database.
     * Exact retries return Replayed with the original result.
     * Conflicting digest or receipt returns Conflict without overwriting the first committed result.
     */
    public function acknowledge(FeedScope $scope, FeedBoundary $boundary, FeedAcknowledgementRequest $request): FeedAcknowledgementResult;

    /**
     * Return the manifest for the exact requested generation, or null if absent.
     * Never substitutes the current generation when the requested generation does not exist.
     */
    public function manifest(FeedScope $scope, string $windowId, int $generation): ?WindowManifest;
}
