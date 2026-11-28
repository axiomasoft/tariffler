<?php

declare(strict_types=1);

namespace Tariffler\Tests\Unit;

use Illuminate\Database\Migrations\Migrator;
use Illuminate\Support\Facades\Config;
use LogicException;
use Orchestra\Testbench\TestCase;
use Packman\Plugins\Contracts\Registry\PluginInspector;
use Packman\Plugins\Laravel\PluginsServiceProvider;
use Tariffler\Core\TarifflerServiceProvider;

final class ProviderTest extends TestCase
{
    protected function getPackageProviders($app): array
    {
        return [PluginsServiceProvider::class, TarifflerServiceProvider::class];
    }

    public function test_provider_registers_config_plugin_and_migration(): void
    {
        self::assertInstanceOf(TarifflerServiceProvider::class, $this->app->getProvider(TarifflerServiceProvider::class));
        self::assertSame('pgsql', Config::string('tariffler.connection'));
        self::assertContains('tariffler.core', array_column($this->app->make(PluginInspector::class)->describe(), 'id'));
        self::assertArrayHasKey(
            '2026_11_28_000000_create_trf_spaces_table',
            $this->migrationFiles(),
        );
    }

    public function test_migration_rejects_sqlite(): void
    {
        Config::set('tariffler.connection', 'sqlite');
        Config::set('database.default', 'sqlite');
        Config::set('database.connections.sqlite.database', ':memory:');
        $migration = require $this->migrationFiles()['2026_11_28_000000_create_trf_spaces_table'];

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
