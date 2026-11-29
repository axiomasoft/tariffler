<?php

declare(strict_types=1);

namespace Tariffler\Quotas\Data;

use InvalidArgumentException;
use Tariffler\Quotas\Funding\MinorUnits;
use Tariffler\Quotas\Storage\UsageStore;

/** The host attests the original consent and approval terms through the record command proof. */
final readonly class PreapprovedBasis
{
    public string $consentId;

    /** @var numeric-string */
    public string $billableMax;

    public function __construct(
        string $consentId,
        string $billableMax,
        public bool $allowsPostpaidWithoutReservation,
        public bool $requiresHardLimit,
        public ?int $knownEpoch = null,
    ) {
        if ($knownEpoch !== null && $knownEpoch < 1) {
            throw new InvalidArgumentException('An original approval epoch must be positive.');
        }
        $this->consentId = UsageStore::uuid($consentId);
        $this->billableMax = MinorUnits::validate($billableMax);
    }
}
