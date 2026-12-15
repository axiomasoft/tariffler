<?php

declare(strict_types=1);

namespace Tariffler\Quotas\Delivery;

use Closure;
use Tariffler\Core\Data\Ref;
use Tariffler\Quotas\Contracts\BillingRouteSupport;
use Tariffler\Quotas\Data\BillingRouteProof;

/** Adapts a host's route qualifier without a dependency on its billing package. */
final readonly class BillingRouteAdapter implements BillingRouteSupport
{
    /** @param Closure(Ref, string, string, Ref): ?BillingRouteProof $qualifier */
    public function __construct(private Closure $qualifier) {}

    public function qualify(Ref $basis, string $meter, string $unit, Ref $priceRef): ?BillingRouteProof
    {
        return ($this->qualifier)($basis, $meter, $unit, $priceRef);
    }
}
