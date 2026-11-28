<?php

declare(strict_types=1);

return [
    // Run php artisan migrate --database=<connection> to apply the core migrations here.
    'connection' => env('TARIFFLER_CONNECTION', env('TARIFFLER_DB_CONNECTION', 'pgsql')),
    'lock_timeout_ms' => 2000,
];
