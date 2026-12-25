<?php

declare(strict_types=1);

namespace Tariffler\Quotas\Data;

use InvalidArgumentException;
use Tariffler\Quotas\Enums\FeedPositionStatus;
use Tariffler\Quotas\Funding\MinorUnits;

/**
 * Highest contiguous confirmed outSeq within a captured FeedBoundary for one recipient scope.
 * Distinguishes empty continuous delivery (0), missing receipt, physical outbox gap, and receipt conflict.
 */
final readonly class FeedPosition
{
    /** @var numeric-string */
    public string $confirmedThrough;

    /** @var numeric-string|null */
    public ?string $firstGapSeq;

    public bool $blocksSeal;

    public function __construct(
        public FeedBoundary $boundary,
        string $confirmedThrough,
        public FeedPositionStatus $status,
        ?string $firstGapSeq = null,
        ?bool $blocksSeal = null,
        public ?string $reason = null,
    ) {
        $this->confirmedThrough = MinorUnits::validate($confirmedThrough);
        if (bccomp($this->confirmedThrough, $boundary->outThrough, 0) > 0) {
            throw new InvalidArgumentException('Confirmed position cannot exceed boundary outThrough.');
        }
        $this->firstGapSeq = $firstGapSeq === null ? null : MinorUnits::validate($firstGapSeq);
        if ($status === FeedPositionStatus::Continuous) {
            if ($this->confirmedThrough !== $boundary->outThrough || $this->firstGapSeq !== null) {
                throw new InvalidArgumentException('A continuous position must reach boundary outThrough without a gap.');
            }
            $this->blocksSeal = $blocksSeal ?? false;
            if ($this->blocksSeal) {
                throw new InvalidArgumentException('A continuous position cannot block sealing.');
            }
        } else {
            if ($this->firstGapSeq === null || $this->firstGapSeq === '0') {
                throw new InvalidArgumentException('A non-continuous position requires a positive firstGapSeq.');
            }
            if (bccomp($this->firstGapSeq, $boundary->outThrough, 0) > 0) {
                throw new InvalidArgumentException('firstGapSeq cannot exceed boundary outThrough.');
            }
            if (bccomp($this->firstGapSeq, bcadd($this->confirmedThrough, '1', 0), 0) !== 0) {
                throw new InvalidArgumentException('firstGapSeq must immediately follow confirmedThrough.');
            }
            $this->blocksSeal = $blocksSeal ?? true;
            if (! $this->blocksSeal) {
                throw new InvalidArgumentException('Missing receipts, physical gaps, and conflicts must block sealing.');
            }
        }
    }

    /**
     * @return array{
     *     window_id: string,
     *     scope_digest: string,
     *     out_through: numeric-string,
     *     confirmed_through: numeric-string,
     *     status: string,
     *     first_gap_seq: ?numeric-string,
     *     blocks_seal: bool,
     *     reason: ?string
     * }
     */
    public function toArray(): array
    {
        return [
            'window_id' => $this->boundary->window->id,
            'scope_digest' => $this->boundary->scopeDigest,
            'out_through' => $this->boundary->outThrough,
            'confirmed_through' => $this->confirmedThrough,
            'status' => $this->status->value,
            'first_gap_seq' => $this->firstGapSeq,
            'blocks_seal' => $this->blocksSeal,
            'reason' => $this->reason,
        ];
    }
}
