<?php

declare(strict_types=1);

namespace Tariffler\Quotas\Delivery;

use Tariffler\Core\Data\CanonicalJson;

final class DeliveryDigest
{
    /**
     * SHA-256 of a canonical JSON array of pairs, in the supplied order.
     * Use decimal-string positions in ascending order for attestations and acknowledgements.
     *
     * @param  iterable<array{string, string}>  $pairs
     */
    public static function pairs(iterable $pairs): string
    {
        $hash = hash_init('sha256');
        $separator = '[';
        foreach ($pairs as $pair) {
            hash_update($hash, $separator.CanonicalJson::encode($pair));
            $separator = ',';
        }
        if ($separator === '[') {
            hash_update($hash, '[');
        }
        hash_update($hash, ']');

        return hash_final($hash);
    }
}
