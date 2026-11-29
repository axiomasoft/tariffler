<?php

declare(strict_types=1);

namespace Tariffler\Quotas\Data;

use Tariffler\Core\Data\CommandReceipt;
use Tariffler\Quotas\Enums\ResolutionDisposition;

final readonly class ResolutionReceipt
{
    public ?string $resolutionId;

    public ?string $quantity;

    public ?ResolutionDisposition $disposition;

    public ?string $reason;

    public bool $replayed;

    public function __construct(public CommandReceipt $command)
    {
        /** @var array{quantity?: string, disposition?: string, reason?: string, resolution_replay?: bool} $body */
        $body = $command->resultBody;
        $this->resolutionId = $command->resultRef;
        $this->quantity = $body['quantity'] ?? null;
        $this->disposition = isset($body['disposition']) ? ResolutionDisposition::from($body['disposition']) : null;
        $this->reason = $body['reason'] ?? null;
        $this->replayed = $command->replayed || ($body['resolution_replay'] ?? false);
    }
}
