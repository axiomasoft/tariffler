<?php

declare(strict_types=1);

namespace Tariffler\Core\Data;

use DateTimeImmutable;
use InvalidArgumentException;
use Tariffler\Core\Enums\CommandResultCode;

/** The result of a journal callback. A policy write supplies both its epoch and its recording time. */
final readonly class CommandEffect
{
    /** @param array<string, mixed> $body */
    public function __construct(
        public CommandResultCode $code = CommandResultCode::Succeeded,
        public ?string $ref = null,
        public array $body = [],
        public ?int $policyEpoch = null,
        public ?DateTimeImmutable $recordedAt = null,
    ) {
        if (! in_array($code, [CommandResultCode::Succeeded, CommandResultCode::Rejected], true)
            || (($policyEpoch === null) !== ($recordedAt === null))
            || ($policyEpoch !== null && ($policyEpoch < 1 || $code !== CommandResultCode::Succeeded))) {
            throw new InvalidArgumentException('A journal callback must return a final result and a complete policy position.');
        }
    }
}
