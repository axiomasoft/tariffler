<?php

declare(strict_types=1);

namespace Tariffler\Quotas\Data;

use Tariffler\Core\Data\AccessQuery;
use Tariffler\Core\Data\AuthorityProof;
use Tariffler\Core\Data\CommandIdentity;
use Tariffler\Core\Data\CommandReceipt;

final readonly class PreparedCommit
{
    public function __construct(
        public CommandIdentity $identity,
        public AccessQuery $query,
        public string $reservationId,
        public UsageFact $fact,
        public ?AuthorityProof $proof = null,
        public ?CommandReceipt $receipt = null,
    ) {}
}
