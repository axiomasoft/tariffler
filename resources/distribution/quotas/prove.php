<?php

declare(strict_types=1);

use Composer\InstalledVersions;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schema;
use Packman\Plugins\Contracts\Registry\PluginInspector;
use Tariffler\Core\Database\CentralConnection;
use Tariffler\Quotas\Funding\GrantLedger;
use Tariffler\Quotas\QuotasServiceProvider;

require __DIR__.'/vendor/autoload.php';

$app = Application::configure(__DIR__)->withExceptions()->create();
$app->make(Kernel::class)->bootstrap();

$package = 'axiomasoft/tariffler-quotas';
if (realpath(InstalledVersions::getInstallPath($package)) !== __DIR__.'/vendor/'.$package
    || InstalledVersions::isInstalled('axiomasoft/tariffler-sponsorship')
    || $app->getProvider(QuotasServiceProvider::class) === null
    || ! in_array('tariffler.quotas', array_column($app->make(PluginInspector::class)->describe(), 'id'), true)
    || ! ($app->make(GrantLedger::class) instanceof GrantLedger)
) {
    throw new RuntimeException('The external core and quotas installation must discover the quotas provider and plugin.');
}

$database = CentralConnection::name();
$schema = Schema::connection($database);
$tables = ['meters', 'pools', 'pool_bindings', 'consents', 'pool_balances', 'grants', 'binding_windows', 'consent_windows', 'movements'];
$options = ['--database' => $database, '--force' => true];
if (Artisan::call('migrate', $options) !== 0) {
    throw new RuntimeException(Artisan::output());
}
try {
    foreach ($tables as $table) {
        if (! $schema->hasTable('trf_'.$table)) {
            throw new RuntimeException("Missing installed quotas table: $table");
        }
    }
} finally {
    if (Artisan::call('migrate:rollback', $options) !== 0) {
        throw new RuntimeException(Artisan::output());
    }
}
foreach ($tables as $table) {
    if ($schema->hasTable('trf_'.$table)) {
        throw new RuntimeException("Quotas table survived rollback: $table");
    }
}

echo "Core and quotas installed without sponsorship. All nine quotas tables migrated and rolled back.\n";
