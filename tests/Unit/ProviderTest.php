<?php

declare(strict_types=1);

namespace Tariffler\Tests\Unit;

use Illuminate\Database\Migrations\Migrator;
use Illuminate\Support\Facades\Config;
use LogicException;
use Orchestra\Testbench\TestCase;
use Packman\Plugins\Contracts\Registry\PluginInspector;
use Packman\Plugins\Laravel\PluginsServiceProvider;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Process\Process;
use Tariffler\Core\TarifflerServiceProvider;

final class ProviderTest extends TestCase
{
    protected function getPackageProviders($app): array
    {
        return [PluginsServiceProvider::class, TarifflerServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set('database.default', 'pgsql');
    }

    public function test_provider_registers_config_plugin_and_migration(): void
    {
        self::assertInstanceOf(TarifflerServiceProvider::class, $this->app->getProvider(TarifflerServiceProvider::class));
        self::assertArrayHasKey('connection', Config::array('tariffler'));
        self::assertContains('tariffler.core', array_column($this->app->make(PluginInspector::class)->describe(), 'id'));
        self::assertSame([], $this->migrationFiles());
    }

    #[DataProvider('connectionEnvironment')]
    public function test_connection_environment_precedence(string|false $primary, string|false $legacy, ?string $expected): void
    {
        $root = dirname(__DIR__, 2);
        $process = new Process(
            command: [PHP_BINARY, '-r', <<<'PHP'
                require 'vendor/autoload.php';
                $config = require 'packages/core/config/tariffler.php';
                echo json_encode($config['connection'], JSON_THROW_ON_ERROR);
                PHP],
            cwd: $root,
            env: ['TARIFFLER_CONNECTION' => $primary, 'TARIFFLER_DB_CONNECTION' => $legacy],
        );

        self::assertSame($expected, json_decode($process->mustRun()->getOutput(), true, flags: JSON_THROW_ON_ERROR));
    }

    /** @return array<string, array{string|false, string|false, ?string}> */
    public static function connectionEnvironment(): array
    {
        return [
            'primary wins' => ['central', 'pgsql', 'central'],
            'legacy fallback' => [false, 'legacy_central', 'legacy_central'],
            'default' => [false, false, 'pgsql'],
            'explicit null' => ['(null)', 'legacy_central', null],
        ];
    }

    public function test_migration_rejects_sqlite(): void
    {
        Config::set('tariffler.connection', 'sqlite');
        Config::set('database.default', 'sqlite');
        Config::set('database.connections.sqlite.database', ':memory:');
        $migration = require dirname(__DIR__, 2).'/packages/core/database/migrations/2026_11_28_000000_create_trf_spaces_table.php';

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('Tariffler migrations require PostgreSQL.');
        $migration->up();
    }

    /** @return array<string, string> */
    private function migrationFiles(): array
    {
        $migrator = $this->app->make(Migrator::class);

        return $migrator->getMigrationFiles($migrator->paths());
    }
}
