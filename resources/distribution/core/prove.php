<?php

declare(strict_types=1);

use Composer\InstalledVersions;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Schema;
use Packman\Plugins\Contracts\Registry\PluginInspector;
use Tariffler\Core\TarifflerServiceProvider;

require __DIR__.'/vendor/autoload.php';

$app = Application::configure(__DIR__)->create();
$app->make(Kernel::class)->bootstrap();

$expectedPath = __DIR__.'/vendor/axiomasoft/tariffler';
if (realpath(InstalledVersions::getInstallPath('axiomasoft/tariffler')) !== $expectedPath
    || $app->getProvider(TarifflerServiceProvider::class) === null
    || ! in_array('tariffler.core', array_column($app->make(PluginInspector::class)->describe(), 'id'), true)
) {
    throw new RuntimeException('The archived core package and its discovered provider must be installed.');
}

$database = Config::string('tariffler.connection');
$schema = Schema::connection($database);
if ($schema->hasTable('trf_spaces')) {
    throw new RuntimeException('The consumer requires a test database without trf_spaces.');
}

if (Artisan::call('migrate', ['--database' => $database, '--force' => true]) !== 0) {
    throw new RuntimeException(Artisan::output());
}

try {
    if (! $schema->hasTable('trf_spaces')
        || $schema->getConnection()->scalar("SELECT count(*) FROM pg_extension WHERE extname = 'btree_gist'") !== 1
    ) {
        throw new RuntimeException('The installed core migration must create trf_spaces and enable btree_gist.');
    }
} finally {
    if (Artisan::call('migrate:rollback', ['--database' => $database, '--force' => true]) !== 0) {
        throw new RuntimeException(Artisan::output());
    }
}

if ($schema->hasTable('trf_spaces')) {
    throw new RuntimeException('The installed migration must remove trf_spaces on rollback.');
}

echo "Core archive, Laravel discovery and PostgreSQL migration verified.\n";
