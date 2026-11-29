<?php

declare(strict_types=1);

namespace Tariffler\Core\Database;

use Illuminate\Database\PostgresConnection;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use LogicException;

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

    public static function database(bool $direct = false): PostgresConnection
    {
        $name = self::name();
        if ($direct) {
            $name = explode('::', $name, 2)[0].'::direct';
        }
        $database = DB::connection($name);
        if (! $database instanceof PostgresConnection) {
            throw new LogicException('Tariffler storage requires PostgreSQL.');
        }

        return $database;
    }
}
