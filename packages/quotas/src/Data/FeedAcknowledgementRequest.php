<?php

declare(strict_types=1);

namespace Tariffler\Quotas\Data;

use InvalidArgumentException;
use Tariffler\Core\Data\Ref;
use Tariffler\Quotas\Funding\MinorUnits;
use Tariffler\Quotas\Storage\UsageStore;

final readonly class FeedAcknowledgementRequest
{
    public string $outboxId;

    /** @var numeric-string */
    public string $outSeq;

    public string $receiptRef;

    public function __construct(
        string $outboxId,
        string $outSeq,
        public string $lineDigest,
        string $receiptRef,
    ) {
        $this->outboxId = UsageStore::uuid($outboxId);
        $this->outSeq = MinorUnits::validate($outSeq);
        if ($this->outSeq === '0') {
            throw new InvalidArgumentException('Acknowledgement outSeq must be positive.');
        }
        if (preg_match('/^[0-9a-f]{64}$/D', $lineDigest) !== 1) {
            throw new InvalidArgumentException('Acknowledgement lineDigest must be a lowercase SHA-256 hex digest.');
        }
        $this->receiptRef = Ref::normalizeId($receiptRef);
        if ($this->receiptRef === '') {
            throw new InvalidArgumentException('Acknowledgement receiptRef must be non-empty.');
        }
    }

    /** @return array{outbox_id: string, out_seq: numeric-string, line_digest: string, receipt_ref: string} */
    public function toArray(): array
    {
        return [
            'outbox_id' => $this->outboxId,
            'out_seq' => $this->outSeq,
            'line_digest' => $this->lineDigest,
            'receipt_ref' => $this->receiptRef,
        ];
    }
}
