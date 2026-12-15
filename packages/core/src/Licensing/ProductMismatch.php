<?php

declare(strict_types=1);

namespace Tariffler\Core\Licensing;

use DomainException;

final class ProductMismatch extends DomainException
{
    public function __construct()
    {
        parent::__construct('PRODUCT_MISMATCH', 403);
    }

    /** @return array<string,mixed> RFC 9457 response for the consuming HTTP adapter. */
    public function problem(): array
    {
        return [
            'type' => 'urn:axioma:problem:license:product_mismatch',
            'title' => 'License issued for another product',
            'status' => $this->getCode(),
            'code' => 'axioma.license.product_mismatch',
            'violations' => [['field' => 'productCode', 'code' => $this->getMessage()]],
        ];
    }
}
