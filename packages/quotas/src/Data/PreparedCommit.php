<?php

declare(strict_types=1);

namespace Tariffler\Quotas\Data;

use DateTimeImmutable;
use Tariffler\Core\Data\AccessQuery;
use Tariffler\Core\Data\AuthorityProof;
use Tariffler\Core\Data\CommandIdentity;
use Tariffler\Core\Data\CommandReceipt;

readonly class PreparedCommit
{
    public string $reservation;

    public ?AllocationResult $immediateResult;

    public function __construct(
        public CommandIdentity $identity,
        public AccessQuery $query,
        public string $reservationId,
        public UsageFact $fact,
        public ?AuthorityProof $proof = null,
        public ?CommandReceipt $receipt = null,
        public DateTimeImmutable $preparedAt = new DateTimeImmutable,
    ) {
        $this->reservation = $reservationId;
        $this->immediateResult = $receipt === null ? null : new AllocationResult($receipt);
    }
}
