<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Config;
use Orchestra\Testbench\Foundation\Application;
use Packman\Plugins\Laravel\PluginsServiceProvider;
use Tariffler\Core\Catalog\SetOverride;
use Tariffler\Core\Data\AdminProof;
use Tariffler\Core\Data\Ref;
use Tariffler\Core\Enums\OverrideAction;
use Tariffler\Core\Storage\CatalogStore;
use Tariffler\Core\TarifflerServiceProvider;

require dirname(__DIR__, 5).'/vendor/autoload.php';

[, $schema, $prefix, $space, $overrideKey, $featureId, $assignmentId] = $argv;
$app = Application::create(options: ['extra' => [
    'providers' => [PluginsServiceProvider::class, TarifflerServiceProvider::class],
]]);
Config::set('tariffler.lock_timeout_ms', 10000);
$overrides = $app->make(SetOverride::class);
$database = $app->make(CatalogStore::class)->connection();
$database->setTablePrefix($prefix);
$database->statement("SELECT set_config('search_path', ?, false)", [$schema]);

$database->beginTransaction();
try {
    $session = $database->selectOne('SELECT pg_backend_pid() AS pid, transaction_timestamp()::text AS started_at');
    echo json_encode($session, JSON_THROW_ON_ERROR).PHP_EOL;
    if (trim((string) fgets(STDIN)) !== 'override') {
        throw new RuntimeException('Override barrier was not released.');
    }

    $actor = new Ref('test', 'user', 'actor');
    $source = new Ref('test', 'source', 'authority-import');
    $target = new Ref('acme', 'school', 'school-A');
    $authority = new Ref('test', 'authority', 'identity');
    $evidence = new Ref('commerce', 'evidence', 'approval');
    $from = new DateTimeImmutable('2026-04-10T00:00:00Z');
    $until = new DateTimeImmutable('2026-04-20T00:00:00Z');
    $value = ['limit_minor' => '4'];
    $input = SetOverride::input(
        $target,
        $featureId,
        OverrideAction::NarrowLimit,
        $from,
        $until,
        $authority,
        $evidence,
        'site-1',
        $assignmentId,
        $value,
        priority: 0,
    );
    $loser = $overrides->override(
        $space,
        $overrideKey,
        $target,
        $featureId,
        OverrideAction::NarrowLimit,
        $from,
        $until,
        1,
        'concurrent-override-loser',
        new AdminProof(
            $actor,
            $source,
            $space,
            SetOverride::ACTION,
            $overrideKey,
            'concurrent-override-loser',
            AdminProof::digest($actor, $source, $space, SetOverride::ACTION, $overrideKey, 'concurrent-override-loser', 1, $input),
            new DateTimeImmutable('+5 minutes'),
        ),
        $authority,
        $evidence,
        'site-1',
        $assignmentId,
        $value,
        priority: 0,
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
