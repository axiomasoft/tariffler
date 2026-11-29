<?php

declare(strict_types=1);

namespace Tariffler\Quotas\Data;

use DateTimeImmutable;
use InvalidArgumentException;
use Tariffler\Core\Data\CanonicalJson;

final readonly class BillingRouteProof
{
    /** @param array<string, mixed> $commercialMapping Exact, versioned rating inputs from the qualified route. */
    public function __construct(
        public string $version,
        public DateTimeImmutable $validUntil,
        public array $commercialMapping,
    ) {
        if ($version === '') {
            throw new InvalidArgumentException('A qualified billing route requires a version.');
        }
        CanonicalJson::encodeStoredObject((object) $commercialMapping);
    }
}
