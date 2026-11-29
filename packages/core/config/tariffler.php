<?php

declare(strict_types=1);

return [
    // Run php artisan migrate --database=<connection> to apply the core migrations here.
    'connection' => env('TARIFFLER_CONNECTION', env('TARIFFLER_DB_CONNECTION', 'pgsql')),
    'lock_timeout_ms' => 2000,
    'retry' => ['max_attempts' => 3, 'backoff_ms' => 25],
    'digest_version' => 1,
    'authority' => [
        'verifier' => null,
        'max_staleness_seconds' => 60,
        'require_proof_for_read' => true,
    ],
];
