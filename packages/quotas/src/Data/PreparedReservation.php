<?php

declare(strict_types=1);

namespace Tariffler\Quotas\Data;

use DateTimeImmutable;
use Tariffler\Core\Data\AccessQuery;
use Tariffler\Core\Data\AuthorityProof;
use Tariffler\Core\Data\CommandIdentity;

readonly class PreparedReservation
{
    public string $meter;

    public ?BillingRouteProof $capability;

    public ?ReservationReceipt $immediateReceipt;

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
        public DateTimeImmutable $preparedAt = new DateTimeImmutable,
    ) {
        $this->meter = $meterId;
        $this->capability = $billingProof;
        $this->immediateReceipt = $receipt;
    }
}
