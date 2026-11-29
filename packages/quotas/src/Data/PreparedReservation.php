<?php

declare(strict_types=1);

namespace Tariffler\Quotas\Data;

use Tariffler\Core\Data\AccessQuery;
use Tariffler\Core\Data\AuthorityProof;
use Tariffler\Core\Data\CommandIdentity;

final readonly class PreparedReservation
{
    /** @param numeric-string $maximum */
    public function __construct(
        public CommandIdentity $identity,
        public AccessQuery $query,
        public string $meterId,
        /** @var numeric-string */
        public string $maximum,
        public ?AuthorityProof $proof = null,
        public ?string $consentId = null,
        public ?BillingRouteProof $billingProof = null,
        public ?ReservationReceipt $receipt = null,
    ) {}
}
