<?php

declare(strict_types=1);

namespace Tariffler\Core\Data;

use DateTimeImmutable;
use Tariffler\Core\Enums\CommandResultCode;

final readonly class CommandReceipt
{
    public string $spaceId;

    public ?string $resultRef;

    public string $operationKey;

    /** @param array<string, mixed> $resultBody */
    public function __construct(
        string $spaceId,
        public Ref $source,
        public string $kind,
        string $operationKey,
        public string $inputDigest,
        public CommandResultCode $resultCode,
        public bool $replayed,
        ?string $resultRef,
        public array $resultBody,
        public DateTimeImmutable $recordedAt,
        public ?int $policyEpoch = null,
    ) {
        $this->spaceId = Ref::normalizeId($spaceId);
        $this->resultRef = Ref::normalizeId($resultRef);
        $this->operationKey = Ref::normalizeId($operationKey);
    }
}
