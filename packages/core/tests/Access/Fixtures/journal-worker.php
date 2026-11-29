<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Config;
use Orchestra\Testbench\Foundation\Application;
use Packman\Plugins\Laravel\PluginsServiceProvider;
use Tariffler\Core\Data\CommandIdentity;
use Tariffler\Core\Data\Ref;
use Tariffler\Core\Storage\CatalogStore;
use Tariffler\Core\Storage\CommandJournal;
use Tariffler\Core\TarifflerServiceProvider;

require dirname(__DIR__, 5).'/vendor/autoload.php';

[, $schema, $prefix, $space, $payload] = $argv;
$app = Application::create(options: ['extra' => [
    'providers' => [PluginsServiceProvider::class, TarifflerServiceProvider::class],
]]);
Config::set('tariffler.lock_timeout_ms', 5000);
$database = $app->make(CatalogStore::class)->connection();
$database->setTablePrefix($prefix);
$database->selectOne("SELECT set_config('search_path', ?, false)", [$schema], false);

echo $database->scalar('SELECT pg_backend_pid()', [], false).PHP_EOL;
if (trim((string) fgets(STDIN)) !== 'run') {
    throw new RuntimeException('The journal barrier was not released.');
}

$identity = CommandIdentity::fromJson(
    new Ref('tariffler', 'space', $space), new Ref('test', 'source', 'journal-worker'),
    'publish_fixture', 'publish-8', $payload,
);
$receipt = $app->make(CommandJournal::class)->run($identity, static function () {
    throw new RuntimeException('The winning receipt must be used in place of the callback.');
});
echo json_encode([
    'result' => $receipt->resultCode->value, 'ref' => $receipt->resultRef,
    'replayed' => $receipt->replayed, 'body' => $receipt->resultBody,
], JSON_THROW_ON_ERROR).PHP_EOL;
