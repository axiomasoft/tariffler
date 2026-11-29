<?php

declare(strict_types=1);

namespace Tariffler\Quotas\Contracts;

use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;
use Tariffler\Quotas\Data\BillableWindow;
use Tariffler\Quotas\Data\DeliveryAcknowledgement;

#[Spi(kind: SpiKind::Implement, since: '1.0')]
interface DeliveryEvidence
{
    /**
     * Read durable local ACKs on the central primary on the caller's transaction. No external I/O.
     * The digest commits to ordered [outSeq, lineDigest] pairs via DeliveryDigest.
     * Report conflicts and ACKs lacking a confirmed contiguous prefix through the requested position.
     *
     * @param  numeric-string  $through
     */
    public function acknowledged(BillableWindow $window, string $through): DeliveryAcknowledgement;
}
