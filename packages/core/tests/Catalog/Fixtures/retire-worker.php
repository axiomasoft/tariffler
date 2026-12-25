<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Config;
use Orchestra\Testbench\Foundation\Application;
use Packman\Plugins\Laravel\PluginsServiceProvider;
use Tariffler\Core\Catalog\RetirePlanVersion;
use Tariffler\Core\Data\AdminProof;
use Tariffler\Core\Data\Ref;
use Tariffler\Core\Storage\CatalogStore;
use Tariffler\Core\TarifflerServiceProvider;

require dirname(__DIR__, 5).'/vendor/autoload.php';

[, $schema, $prefix, $space, $versionId, $expectedRevision] = $argv;
$app = Application::create(options: ['extra' => [
    'providers' => [PluginsServiceProvider::class, TarifflerServiceProvider::class],
]]);
Config::set('tariffler.lock_timeout_ms', 10000);
$retirer = $app->make(RetirePlanVersion::class);
$database = $app->make(CatalogStore::class)->connection();
$database->setTablePrefix($prefix);
$database->statement("SELECT set_config('search_path', ?, false)", [$schema]);

$database->beginTransaction();
try {
    $session = $database->selectOne('SELECT pg_backend_pid() AS pid, transaction_timestamp()::text AS started_at');
    echo json_encode($session, JSON_THROW_ON_ERROR).PHP_EOL;
    if (trim((string) fgets(STDIN)) !== 'retire') {
        throw new RuntimeException('Retire barrier was not released.');
    }

    $actor = new Ref('test', 'user', 'actor');
    $source = new Ref('test', 'source', 'authority-import');
    $revision = (int) $expectedRevision;
    $loser = $retirer->retire(
        $space,
        $versionId,
        $revision,
        'concurrent-retire-loser',
        new AdminProof(
            $actor,
            $source,
            $space,
            RetirePlanVersion::ACTION,
            $versionId,
            'concurrent-retire-loser',
            AdminProof::digest($actor, $source, $space, RetirePlanVersion::ACTION, $versionId, 'concurrent-retire-loser', $revision, []),
            new DateTimeImmutable('+5 minutes'),
        ),
    );
    $database->commit();

    echo json_encode([
        'rejection' => $loser->rejection,
        'epoch' => $loser->policyEpoch,
    ], JSON_THROW_ON_ERROR).PHP_EOL;
} finally {
    if ($database->transactionLevel() > 0) {
        $database->rollBack();
    }
}
