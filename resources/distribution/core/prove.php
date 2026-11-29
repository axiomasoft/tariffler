<?php

declare(strict_types=1);

use Composer\InstalledVersions;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schema;
use Packman\Plugins\Contracts\Registry\PluginInspector;
use Tariffler\Core\Database\CentralConnection;
use Tariffler\Core\TarifflerServiceProvider;

require __DIR__.'/vendor/autoload.php';

foreach ([
    'axiomasoft/tariffler-quotas' => 'Tariffler\\Quotas\\QuotasServiceProvider',
    'axiomasoft/tariffler-sponsorship' => 'Tariffler\\Sponsorship\\SponsorshipServiceProvider',
    'axiomasoft/billium' => 'Billium\\BilliumServiceProvider',
    'filament/filament' => 'Filament\\FilamentServiceProvider',
] as $package => $provider) {
    if (InstalledVersions::isInstalled($package) || class_exists($provider)) {
        throw new RuntimeException("Unexpected optional package in the core-only installation: $package");
    }
}

$app = Application::configure(__DIR__)->withExceptions()->create();
$app->make(Kernel::class)->bootstrap();

$expectedPath = __DIR__.'/vendor/axiomasoft/tariffler';
if (realpath(InstalledVersions::getInstallPath('axiomasoft/tariffler')) !== $expectedPath
    || $app->getProvider(TarifflerServiceProvider::class) === null
    || ! in_array('tariffler.core', array_column($app->make(PluginInspector::class)->describe(), 'id'), true)
) {
    throw new RuntimeException('The archived core package and its discovered provider must be installed.');
}
if (InstalledVersions::isInstalled('axiomasoft/tariffler-sponsorship')
    || class_exists('Tariffler\\Sponsorship\\SponsorshipServiceProvider')
    || InstalledVersions::isInstalled('axiomasoft/tariffler-quotas')
    || class_exists('Tariffler\\Quotas\\QuotasServiceProvider')
) {
    throw new RuntimeException('The core dependency graph must exclude the satellites.');
}

$database = CentralConnection::name();
$schema = Schema::connection($database);
$connection = $schema->getConnection();
$ledger = $connection->table('migrations')->where('migration', '2026_11_28_000000_create_trf_spaces_table');
if ($schema->hasTable('trf_spaces') || ($schema->hasTable('migrations') && $ledger->exists())) {
    throw new RuntimeException('The consumer requires a test database without the Tariffler migration.');
}

if (Artisan::call('migrate', ['--database' => $database, '--force' => true]) !== 0) {
    throw new RuntimeException(Artisan::output());
}

try {
    $appliedRows = $ledger->count();
    if (! $schema->hasTable('trf_spaces')
        || $appliedRows !== 1
        || $connection->scalar("SELECT count(*) FROM pg_extension WHERE extname = 'btree_gist'") !== 1
    ) {
        throw new RuntimeException('The installed core migration must create trf_spaces, enable btree_gist and record one migration row.');
    }
} finally {
    if (Artisan::call('migrate:rollback', ['--database' => $database, '--force' => true]) !== 0) {
        throw new RuntimeException(Artisan::output());
    }
}

$remainingRows = $ledger->count();
if ($schema->hasTable('trf_spaces') || $remainingRows !== 0) {
    throw new RuntimeException('Rollback must remove trf_spaces and its migration row.');
}

printf(
    "PHP %s, Laravel %s, PostgreSQL %s, connection %s, database %s\n",
    PHP_VERSION,
    $app->version(),
    $connection->scalar('SHOW server_version'),
    $database,
    $connection->scalar('SELECT current_database()'),
);
printf("Core provider and plugin discovered. Migration ledger rows after up: %d; after rollback: %d.\n", $appliedRows, $remainingRows);
