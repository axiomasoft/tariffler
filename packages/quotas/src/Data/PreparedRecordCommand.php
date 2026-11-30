<?php

declare(strict_types=1);

namespace Tariffler\Quotas\Data;

use DateTimeImmutable;
use Packman\Attributes\Api;
use Tariffler\Core\Data\AccessQuery;
use Tariffler\Core\Data\AuthorityProof;
use Tariffler\Core\Data\CommandIdentity;

#[Api(since: '1.0')]
final readonly class PreparedRecordCommand
{
    public function __construct(
        public CommandIdentity $identity,
        public AccessQuery $query,
        public AuthorityProof $proof,
        public PreapprovedBasis $basis,
        public UsageFact $fact,
        public ?BillingRouteProof $capability,
        public ?AllocationResult $immediateResult,
        public DateTimeImmutable $preparedAt = new DateTimeImmutable,
    ) {}
}
