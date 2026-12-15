<?php

declare(strict_types=1);

namespace Tariffler\Tests\Unit;

use Illuminate\Database\Migrations\Migrator;
use Illuminate\Foundation\Application;
use Orchestra\Testbench\TestCase;
use Packman\Plugins\Laravel\PluginsServiceProvider;
use Packman\Schema\Contracts\Migration\SchemaSets;
use Packman\Schema\Laravel\SchemaServiceProvider;
use Tariffler\Core\TarifflerServiceProvider;
use Tariffler\Quotas\QuotasServiceProvider;
use Tariffler\Sponsorship\SponsorshipServiceProvider;

final class S21MigrationGuardTest extends TestCase
{
    public function test_auto_load_migrations_false_prevents_all_three_tariffler_providers_from_leaking_paths_and_exposes_schema_sets(): void
    {
        $app = new Application(dirname(__DIR__, 2));
        $app->instance('config', clone $this->app->make('config'));
        $app->make('config')->set('database.default', 'pgsql');
        $app->make('config')->set('packman.schema.auto_load_migrations', false);

        foreach ([
            'files',
            'events',
            'db.factory',
            'db',
            'migration.repository',
            'migrator',
        ] as $service) {
            $app->instance($service, $this->app->make($service));
        }

        $schemaProvider = new SchemaServiceProvider($app);
        $pluginsProvider = new PluginsServiceProvider($app);
        $coreProvider = new TarifflerServiceProvider($app);
        $quotasProvider = new QuotasServiceProvider($app);
        $sponsorshipProvider = new SponsorshipServiceProvider($app);

        foreach ([$schemaProvider, $pluginsProvider, $coreProvider, $quotasProvider, $sponsorshipProvider] as $provider) {
            $provider->register();
        }
        foreach ([$schemaProvider, $pluginsProvider, $coreProvider, $quotasProvider, $sponsorshipProvider] as $provider) {
            $provider->boot();
        }

        $expectedPaths = [
            realpath(dirname(__DIR__, 2).'/packages/core/database/migrations'),
            realpath(dirname(__DIR__, 2).'/packages/quotas/database/migrations'),
            realpath(dirname(__DIR__, 2).'/packages/sponsorship/database/migrations'),
        ];
        foreach ($expectedPaths as $expectedPath) {
            self::assertIsString($expectedPath);
        }

        /** @var Migrator $migrator */
        $migrator = $app->make('migrator');
        $resolvedPaths = array_map(
            static fn (string $path): string => realpath($path) ?: $path,
            $migrator->paths(),
        );
        $packagesRoot = realpath(dirname(__DIR__, 2).'/packages');
        self::assertIsString($packagesRoot);

        $leaked = array_values(array_filter(
            $resolvedPaths,
            static fn (string $path): bool => in_array($path, $expectedPaths, true)
                || str_starts_with($path, $packagesRoot.DIRECTORY_SEPARATOR),
        ));
        self::assertSame([], $leaked);

        /** @var SchemaSets $schemaSets */
        $schemaSets = $app->make(SchemaSets::class);
        $ids = array_map(static fn ($set): string => $set->id(), $schemaSets->all());
        self::assertContains('axiomasoft/tariffler:central', $ids);
        self::assertContains('axiomasoft/tariffler-quotas:central', $ids);
        self::assertContains('axiomasoft/tariffler-sponsorship:central', $ids);
    }

    public function test_default_config_never_auto_loads_package_migrations_after_paritone_cutover(): void
    {
        $app = new Application(dirname(__DIR__, 2));
        $app->instance('config', clone $this->app->make('config'));
        $app->make('config')->set('database.default', 'pgsql');

        foreach (['files', 'events', 'db.factory', 'db', 'migration.repository', 'migrator'] as $service) {
            $app->instance($service, $this->app->make($service));
        }

        $providers = [
            new PluginsServiceProvider($app),
            new TarifflerServiceProvider($app),
            new QuotasServiceProvider($app),
            new SponsorshipServiceProvider($app),
        ];
        foreach ($providers as $provider) {
            $provider->register();
        }
        foreach ($providers as $provider) {
            $provider->boot();
        }

        /** @var Migrator $migrator */
        $migrator = $app->make('migrator');
        $paths = array_map(static fn (string $p): string => realpath($p) ?: $p, $migrator->paths());

        self::assertNotContains(realpath(dirname(__DIR__, 2).'/packages/core/database/migrations'), $paths);
        self::assertNotContains(realpath(dirname(__DIR__, 2).'/packages/quotas/database/migrations'), $paths);
        self::assertNotContains(realpath(dirname(__DIR__, 2).'/packages/sponsorship/database/migrations'), $paths);
    }
}
