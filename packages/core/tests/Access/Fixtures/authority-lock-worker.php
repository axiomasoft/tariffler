<?php

declare(strict_types=1);

use Orchestra\Testbench\Foundation\Application;
use Packman\Plugins\Laravel\PluginsServiceProvider;
use Tariffler\Core\Storage\CatalogStore;
use Tariffler\Core\TarifflerServiceProvider;

require dirname(__DIR__, 5).'/vendor/autoload.php';

[, $schema, $prefix, $space, $waitingPid] = $argv;
$app = Application::create(options: ['extra' => [
    'providers' => [PluginsServiceProvider::class, TarifflerServiceProvider::class],
]]);
$database = $app->make(CatalogStore::class)->connection();
$database->setTablePrefix($prefix);
$database->selectOne("SELECT set_config('search_path', ?, false)", [$schema], false);

$database->transaction(function () use ($database, $space, $waitingPid): void {
    $database->table('trf_authority_heads')->where('space_id', $space)->where('head_kind', 'subject')->lockForUpdate()->get();
    echo "locked\n";
    $expires = trim((string) fgets(STDIN));
    $deadline = microtime(true) + 3;
    do {
        $database->select('SELECT pg_stat_clear_snapshot()', [], false);
        $waiting = $database->scalar('SELECT pg_backend_pid() = ANY(pg_blocking_pids(?))', [$waitingPid], false);
        if ($waiting) {
            $database->select(
                'SELECT pg_sleep(greatest(extract(epoch FROM ?::timestamptz - clock_timestamp()), 0) + 0.05)',
                [$expires], false,
            );

            return;
        }
        usleep(5_000);
    } while (microtime(true) < $deadline);

    throw new RuntimeException('The decision did not wait for the authority head.');
});
