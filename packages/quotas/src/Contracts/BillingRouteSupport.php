<?php

declare(strict_types=1);

namespace Tariffler\Quotas\Contracts;

use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;
use Tariffler\Core\Data\Ref;
use Tariffler\Quotas\Data\BillingRouteProof;

#[Spi(kind: SpiKind::Implement, since: '1.0')]
interface BillingRouteSupport
{
    /** Qualify the exact basis, meter version, unit and price outside the economic transaction. */
    public function qualify(Ref $basis, string $meter, string $unit, Ref $priceRef): ?BillingRouteProof;
}
