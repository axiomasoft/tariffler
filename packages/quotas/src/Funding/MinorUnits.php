<?php

declare(strict_types=1);

namespace Tariffler\Quotas\Funding;

use InvalidArgumentException;

/** @internal */
final class MinorUnits
{
    /** @return numeric-string */
    public static function validate(string $value): string
    {
        if (! is_numeric($value) || strlen($value) > 38 || preg_match('/^(0|[1-9][0-9]*)$/D', $value) !== 1) {
            throw new InvalidArgumentException('A quantity must be a canonical numeric(38,0) decimal string.');
        }

        return $value;
    }

    /**
     * @param  numeric-string  $left
     * @param  numeric-string  $right
     * @return numeric-string
     */
    public static function min(string $left, string $right): string
    {
        return bccomp($left, $right, 0) <= 0 ? $left : $right;
    }

    /**
     * @param  numeric-string  $left
     * @param  numeric-string  $right
     * @return numeric-string
     */
    public static function max(string $left, string $right): string
    {
        return bccomp($left, $right, 0) >= 0 ? $left : $right;
    }
}
