<?php

declare(strict_types=1);

namespace Tariffler\Quotas\Data;

use Tariffler\Core\Data\CommandReceipt;

final readonly class CapacityHoldReceipt
{
    public ?string $holdId;

    public ?int $version;

    public ?string $state;

    public function __construct(public CommandReceipt $command)
    {
        $this->holdId = $command->resultRef;
        /** @var array{version?: int|string, state?: string} $body */
        $body = $command->resultBody;
        $this->version = isset($body['version']) ? (int) $body['version'] : null;
        $this->state = $body['state'] ?? null;
    }
}
