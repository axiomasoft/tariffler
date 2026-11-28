<?php

declare(strict_types=1);

namespace Tariffler\Core\Database;

use Illuminate\Support\Facades\Config;
use InvalidArgumentException;

/** @internal */
final class CentralConnection
{
    public static function name(): string
    {
        $name = Config::get('tariffler.connection') ?? 'pgsql';

        if (! is_string($name) || $name === '') {
            throw new InvalidArgumentException('Tariffler connection must be a connection name or null.');
        }

        return $name;
    }
}
