<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Config;
use Packman\Plugins\Contracts\Registry\PluginInspector;
use Tariffler\Tests\Consumer\ExternalMeterUpgrade;
use Tariffler\Tests\Consumer\QuotaSandbox;

error_reporting(E_ALL);
set_exception_handler(static function (Throwable $error): never {
    fwrite(STDERR, (string) $error.PHP_EOL);
    exit(1);
});

require __DIR__.'/vendor/autoload.php';
require __DIR__.'/ArchiveApplication.php';
require __DIR__.'/QuotaSandbox.php';

[$script, $profile, $candidate] = $argv;
$phase = $argv[3] ?? 'prove';
$archive = new ArchiveApplication($candidate);
$app = $archive->app;
if ($profile === 'external-meter') {
    require __DIR__.'/QuotaFixture.php';
    require __DIR__.'/ExternalMeterUpgrade.php';
}
$sandbox = new QuotaSandbox($argv[4] ?? null);
$statePath = __DIR__.'/upgrade-state.json';
$preserve = false;
try {
    if (in_array($phase, ['after', 'retire', 'cleanup'], true)) {
        $sandbox->resume();
    }
    if ($phase === 'cleanup') {
        return;
    }
    if ($phase === 'retire') {
        // This separate Laravel process attempts to build a registry with meter@1 disabled.
        Config::set('example-meter.disable_v1', true);
        $app->make(PluginInspector::class)->describe();
        throw new RuntimeException('Expected the Packman registry to reject retirement.');
    }
    $installation = $archive->installation($profile, $phase === 'before' ? '1.0.0' : '2.0.0');
    if ($phase !== 'after') {
        $sandbox->open(freezeClock: in_array($profile, ['core+quotas', 'runtime-all', 'external-meter'], true));
    }
    $connection = $sandbox->connection();
    ArchiveApplication::check((int) $connection->scalar('SHOW server_version_num') >= 160000
        && $connection->scalar('SELECT EXISTS (SELECT 1 FROM pg_catalog.pg_extension WHERE extname = ?)', ['btree_gist']),
        'Consumer requires PostgreSQL 16+ with btree_gist.');
    $tables = $archive->tables($profile, $sandbox->tables(), $connection->getTablePrefix());
    if ($phase === 'before') {
        $state = (new ExternalMeterUpgrade($app, $sandbox))->before();
        $state['installation'] = $installation;
        if (file_put_contents($statePath, json_encode($state, JSON_THROW_ON_ERROR)) === false) {
            throw new RuntimeException('Cannot persist the v1 consumer receipt.');
        }
        $preserve = true;

        return;
    }
    if ($phase === 'after') {
        $state = json_decode(file_get_contents($statePath), true, flags: JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
        $result = (new ExternalMeterUpgrade($app, $sandbox))->after($state);
        $result['v1_installation'] = $state['installation'];
    } else {
        $prove = require __DIR__.'/prove.php';
        $result = $prove($app, $sandbox, $profile);
    }
    $row = [
        'profile' => $profile, 'php' => PHP_VERSION, 'composer' => getenv('TARIFFLER_COMPOSER_VERSION'),
        'laravel' => $app->version(), 'postgres' => $connection->scalar('SHOW server_version'),
        'candidate' => $archive->candidate(), ...$installation, 'tables' => $tables, 'result' => $result,
    ];
    if (file_put_contents(__DIR__.'/row.json', json_encode($row, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n") === false) {
        throw new RuntimeException('Cannot write the consumer result.');
    }
} finally {
    if (! $preserve && $phase !== 'retire') {
        $sandbox->close();
    }
}
