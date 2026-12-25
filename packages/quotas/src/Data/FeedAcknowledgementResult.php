<?php

declare(strict_types=1);

namespace Tariffler\Quotas\Data;

use InvalidArgumentException;
use Tariffler\Quotas\Enums\FeedAckOutcome;
use Tariffler\Quotas\Funding\MinorUnits;
use Tariffler\Quotas\Storage\UsageStore;

final readonly class FeedAcknowledgementResult
{
    public string $outboxId;

    /** @var numeric-string */
    public string $outSeq;

    public function __construct(
        public FeedAckOutcome $outcome,
        string $outboxId,
        string $outSeq,
        public ?string $committedDigest,
        public ?string $committedReceiptRef,
        public FeedPosition $position,
        public ?string $reason = null,
    ) {
        $this->outboxId = UsageStore::uuid($outboxId);
        $this->outSeq = MinorUnits::validate($outSeq);
        if ($this->outSeq === '0') {
            throw new InvalidArgumentException('Acknowledgement result outSeq must be positive.');
        }
        if ($outcome === FeedAckOutcome::Recorded || $outcome === FeedAckOutcome::Replayed) {
            if ($committedDigest === null || $committedReceiptRef === null) {
                throw new InvalidArgumentException('Recorded and replayed acknowledgements must return committed digest and receipt.');
            }
        }
    }

    /**
     * @return array{
     *     outcome: string,
     *     outbox_id: string,
     *     out_seq: numeric-string,
     *     committed_digest: ?string,
     *     committed_receipt_ref: ?string,
     *     reason: ?string,
     *     position: array{
     *         window_id: string,
     *         scope_digest: string,
     *         out_through: numeric-string,
     *         confirmed_through: numeric-string,
     *         status: string,
     *         first_gap_seq: ?numeric-string,
     *         blocks_seal: bool,
     *         reason: ?string
     *     }
     * }
     */
    public function toArray(): array
    {
        return [
            'outcome' => $this->outcome->value,
            'outbox_id' => $this->outboxId,
            'out_seq' => $this->outSeq,
            'committed_digest' => $this->committedDigest,
            'committed_receipt_ref' => $this->committedReceiptRef,
            'reason' => $this->reason,
            'position' => $this->position->toArray(),
        ];
    }
}
