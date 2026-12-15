<?php

declare(strict_types=1);

namespace Tariffler\Quotas\Data;

use DateTimeImmutable;
use Packman\Attributes\Api;
use Tariffler\Core\Data\AccessQuery;
use Tariffler\Core\Data\AuthorityProof;
use Tariffler\Core\Data\CommandIdentity;
use Tariffler\Core\Data\Ref;

#[Api(since: '1.0')]
final readonly class PreparedDispatchCommand
{
    public function __construct(
        public CommandIdentity $identity,
        public AccessQuery $query,
        public AuthorityProof $proof,
        public string $action,
        public string $reservationId,
        public int $stateVersion,
        public int $fence,
        public ?string $attempt,
        public ?DateTimeImmutable $leaseUntil,
        public ?Ref $noEffect,
        public ?ReservationReceipt $immediateReceipt,
        public DateTimeImmutable $preparedAt = new DateTimeImmutable,
    ) {}
}
