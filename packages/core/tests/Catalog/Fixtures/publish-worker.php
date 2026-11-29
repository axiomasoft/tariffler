<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Config;
use Orchestra\Testbench\Foundation\Application;
use Packman\Plugins\Laravel\PluginsServiceProvider;
use Tariffler\Core\Catalog\PublishPlanVersion;
use Tariffler\Core\Data\AdminProof;
use Tariffler\Core\Data\Ref;
use Tariffler\Core\Storage\CatalogStore;
use Tariffler\Core\TarifflerServiceProvider;

require dirname(__DIR__, 5).'/vendor/autoload.php';

[, $schema, $prefix, $space, $contested, $independent] = $argv;
$app = Application::create(options: ['extra' => [
    'providers' => [PluginsServiceProvider::class, TarifflerServiceProvider::class],
]]);
Config::set('tariffler.lock_timeout_ms', 10000);
$publisher = $app->make(PublishPlanVersion::class);
$database = $app->make(CatalogStore::class)->connection();
$database->setTablePrefix($prefix);
$database->statement("SELECT set_config('search_path', ?, false)", [$schema]);

$database->beginTransaction();
try {
    $session = $database->selectOne('SELECT pg_backend_pid() AS pid, transaction_timestamp()::text AS started_at');
    echo json_encode($session, JSON_THROW_ON_ERROR).PHP_EOL;
    if (trim((string) fgets(STDIN)) !== 'publish') {
        throw new RuntimeException('Publication barrier was not released.');
    }

    $publish = static function (string $version, string $key) use ($publisher, $space) {
        $actor = new Ref('commerce', 'operator', 'catalog-admin');
        $source = new Ref('commerce', 'command-source', 'test');

        return $publisher->publish($space, $version, 3, $key, new AdminProof(
            $actor, $source, $space, PublishPlanVersion::ACTION, $version, $key,
            AdminProof::digest($actor, $source, $space, PublishPlanVersion::ACTION, $version, $key, 3, $publisher->input($space, $version)),
            new DateTimeImmutable('+5 minutes'),
        ));
    };
    $loser = $publish($contested, 'concurrent-loser');
    $later = $publish($independent, 'concurrent-independent');
    $database->commit();

    echo json_encode([
        'rejection' => $loser->rejection,
        'epoch' => $later->policyEpoch,
        'recorded_at' => $later->recordedAt?->format('Y-m-d\TH:i:s.u\Z'),
    ], JSON_THROW_ON_ERROR).PHP_EOL;
} finally {
    if ($database->transactionLevel() > 0) {
        $database->rollBack();
    }
}
