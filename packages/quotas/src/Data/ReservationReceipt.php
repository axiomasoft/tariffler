<?php

declare(strict_types=1);

namespace Tariffler\Quotas\Data;

use DateTimeImmutable;
use Tariffler\Core\Data\CommandReceipt;
use Tariffler\Core\Enums\CommandResultCode;
use Tariffler\Core\Enums\DecisionOutcome;
use Tariffler\Quotas\Enums\ReservationState;

final readonly class ReservationReceipt
{
    public ?string $reservationId;

    public ?ReservationState $state;

    public ?string $snapshotId;

    public ?string $includedMax;

    public ?string $billableMax;

    public ?DateTimeImmutable $leaseUntil;

    public ?int $fence;

    public ?int $stateVersion;

    public ?string $attempt;

    public ?string $reason;

    public ?DecisionOutcome $outcome;

    public bool $dispatchAuthorized;

    /** Status lookups and journal replays never confer a new permission to send. */
    public function __construct(
        public CommandReceipt $command,
        bool $committedDispatch = false,
        public ?ReservationState $currentState = null,
        public ?int $currentFence = null,
        public ?int $currentStateVersion = null,
        public ?string $currentAttempt = null,
        public ?DateTimeImmutable $currentLeaseUntil = null,
    ) {
        /** @var array{state?: string, snapshot_id?: string, included_max?: string, billable_max?: string, lease_until?: string,
         *     fence?: int|string, state_version?: int|string, attempt?: string, reason?: string, outcome?: string} $body
         */
        $body = $command->resultBody;
        $this->reservationId = $command->resultRef;
        $this->state = isset($body['state']) ? ReservationState::from($body['state']) : null;
        $this->snapshotId = $body['snapshot_id'] ?? null;
        $this->includedMax = $body['included_max'] ?? null;
        $this->billableMax = $body['billable_max'] ?? null;
        $this->leaseUntil = isset($body['lease_until']) ? new DateTimeImmutable($body['lease_until']) : null;
        $this->fence = isset($body['fence']) ? (int) $body['fence'] : null;
        $this->stateVersion = isset($body['state_version']) ? (int) $body['state_version'] : null;
        $this->attempt = $body['attempt'] ?? null;
        $this->reason = $body['reason'] ?? null;
        $this->outcome = isset($body['outcome']) ? DecisionOutcome::from($body['outcome']) : null;
        $this->dispatchAuthorized = $committedDispatch && ! $command->replayed
            && $command->resultCode === CommandResultCode::Succeeded && $this->state === ReservationState::Dispatching;
    }
}
