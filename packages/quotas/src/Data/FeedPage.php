<?php

declare(strict_types=1);

namespace Tariffler\Quotas\Data;

use InvalidArgumentException;
use Tariffler\Quotas\Funding\MinorUnits;

/**
 * Bounded page of BillableLine records strictly within (requestedAfter, boundary.outThrough].
 * Stops before any physical outSeq gap so callers never silently skip a missing line.
 */
final readonly class FeedPage
{
    /** @var numeric-string */
    public string $requestedAfter;

    /** @var numeric-string */
    public string $nextCursor;

    /** @var numeric-string|null */
    public ?string $gapAtSeq;

    /** @param list<BillableLine> $lines */
    public function __construct(
        public FeedBoundary $boundary,
        string $requestedAfter,
        public array $lines,
        string $nextCursor,
        public bool $hasMore,
        ?string $gapAtSeq = null,
    ) {
        $this->requestedAfter = MinorUnits::validate($requestedAfter);
        $this->nextCursor = MinorUnits::validate($nextCursor);
        $this->gapAtSeq = $gapAtSeq === null ? null : MinorUnits::validate($gapAtSeq);
        if (bccomp($this->requestedAfter, $boundary->outThrough, 0) > 0) {
            throw new InvalidArgumentException('requestedAfter cannot exceed boundary outThrough.');
        }
        if (bccomp($this->nextCursor, $this->requestedAfter, 0) < 0 || bccomp($this->nextCursor, $boundary->outThrough, 0) > 0) {
            throw new InvalidArgumentException('nextCursor must lie within [requestedAfter, outThrough].');
        }
        $expected = bcadd($this->requestedAfter, '1', 0);
        foreach ($lines as $line) {
            if ($line->spaceId !== $boundary->window->spaceId || $line->windowId !== $boundary->window->id) {
                throw new InvalidArgumentException('Page line does not belong to the boundary window.');
            }
            if ($line->outSeq !== $expected) {
                throw new InvalidArgumentException('Page lines must be contiguous and strictly ascending by outSeq.');
            }
            if (bccomp($line->outSeq, $boundary->outThrough, 0) > 0) {
                throw new InvalidArgumentException('Page line exceeds boundary outThrough.');
            }
            $expected = bcadd($expected, '1', 0);
        }
        $lastSeq = $lines === [] ? $this->requestedAfter : $lines[count($lines) - 1]->outSeq;
        if ($this->nextCursor !== $lastSeq) {
            throw new InvalidArgumentException('nextCursor must equal the last returned outSeq or requestedAfter when empty.');
        }
        if ($this->gapAtSeq !== null) {
            if ($this->hasMore) {
                throw new InvalidArgumentException('A page halted by a physical gap cannot advertise hasMore.');
            }
            if ($this->gapAtSeq !== $expected || bccomp($this->gapAtSeq, $boundary->outThrough, 0) > 0) {
                throw new InvalidArgumentException('gapAtSeq must be the missing outSeq immediately after the returned prefix.');
            }
        }
    }

    public function hasPhysicalGap(): bool
    {
        return $this->gapAtSeq !== null;
    }

    /**
     * @return array{
     *     window_id: string,
     *     out_through: numeric-string,
     *     requested_after: numeric-string,
     *     next_cursor: numeric-string,
     *     has_more: bool,
     *     gap_at_seq: ?numeric-string,
     *     lines: list<array{outbox_id: string, out_seq: numeric-string, line_key: string, export_revision: numeric-string, quantity: numeric-string, mapping_ref: string, digest: string}>
     * }
     */
    public function toArray(): array
    {
        return [
            'window_id' => $this->boundary->window->id,
            'out_through' => $this->boundary->outThrough,
            'requested_after' => $this->requestedAfter,
            'next_cursor' => $this->nextCursor,
            'has_more' => $this->hasMore,
            'gap_at_seq' => $this->gapAtSeq,
            'lines' => array_map(static fn (BillableLine $line): array => [
                'outbox_id' => $line->outboxId,
                'out_seq' => $line->outSeq,
                'line_key' => $line->lineKey,
                'export_revision' => $line->exportRevision,
                'quantity' => $line->quantity,
                'mapping_ref' => $line->mappingRef,
                'digest' => $line->digest,
            ], $this->lines),
        ];
    }
}
