<?php

declare(strict_types=1);

namespace Tariffler\Tests\Postgres;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use LogicException;
use Orchestra\Testbench\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tariffler\Core\TarifflerServiceProvider;

final class SpaceMigrationTest extends TestCase
{
    protected function getPackageProviders($app): array
    {
        return [TarifflerServiceProvider::class];
    }

    #[DataProvider('centralConnectionNames')]
    public function test_space_migration_runs_once_in_the_central_ledger_and_rolls_back(
        ?string $configuredConnection,
        string $central,
        string $alias,
        bool $direct,
    ): void {
        self::assertSame('pgsql', Config::string('database.default'));
        $postgres = Config::array('database.connections.pgsql');
        $postgres['direct'] = $direct ? ['host' => $postgres['host']] : [];
        Config::set("database.connections.$central", $postgres);
        Config::set("database.connections.$alias", $postgres);
        Config::set('tariffler.connection', $configuredConnection);
        Config::set('database.default', 'sqlite');

        $this->app->make('migrator')->path(dirname(__DIR__, 2).'/packages/core/database/migrations');
        $database = DB::connection($central);
        $schema = $database->getSchemaBuilder();
        $options = ['--database' => $central, '--force' => true];
        $migration = '2026_11_28_000000_create_trf_spaces_table';
        self::assertSame($postgres['database'], $database->scalar('SELECT current_database()'));
        self::assertFalse($schema->hasTable('trf_spaces'));

        foreach (['tenant_a', 'tenant_b'] as $tenant) {
            $tenantSchema = 'tariffler_'.bin2hex(random_bytes(8));
            $database->statement("CREATE SCHEMA $tenantSchema");

            try {
                Config::set(key: "database.connections.$tenant", value: array_replace(
                    $postgres,
                    ['search_path' => $tenantSchema],
                ));
                $tenantOptions = ['--database' => $tenant, '--force' => true];
                $exit = Artisan::call('migrate', $tenantOptions);
                self::assertSame(expected: 0, actual: $exit, message: Artisan::output());
                $exit = Artisan::call('migrate', $tenantOptions + ['--pretend' => true]);
                $output = Artisan::output();
                self::assertSame(0, $exit, $output);
                self::assertStringNotContainsString('create table "trf_spaces"', $output);

                $tenantDatabase = DB::connection($tenant);
                self::assertFalse($tenantDatabase->getSchemaBuilder()->hasTable('trf_spaces'));
                self::assertSame(0, $tenantDatabase->table('migrations')->where(column: 'migration', operator: $migration)->count());
                self::assertFalse($schema->hasTable('trf_spaces'));
            } finally {
                DB::purge($tenant);
                $database->statement("DROP SCHEMA $tenantSchema CASCADE");
            }
        }

        $exit = Artisan::call('migrate', $options + ['--pretend' => true]);
        $output = Artisan::output();
        self::assertSame(0, $exit, $output);
        self::assertStringContainsString('create table "trf_spaces"', $output);
        self::assertFalse($schema->hasTable('trf_spaces'));
        self::assertSame(0, $database->table('migrations')->where('migration', $migration)->count());

        $exit = Artisan::call('migrate', $options);
        self::assertSame(0, $exit, Artisan::output());
        try {
            self::assertTrue($schema->hasTable('trf_spaces'));
            self::assertSame(1, $database->scalar("SELECT count(*) FROM pg_extension WHERE extname = 'btree_gist'"));

            $exit = Artisan::call(command: 'migrate', parameters: $options);
            self::assertSame(0, $exit, Artisan::output());
            self::assertSame(1, $database->table('migrations')->where(column: 'migration', operator: $migration)->count());

            try {
                Artisan::call(command: 'migrate:rollback', parameters: ['--database' => $alias, '--force' => true]);
                self::fail('Rollback through another connection to the same database was accepted.');
            } catch (LogicException $exception) {
                self::assertSame(
                    expected: "Tariffler rollback must use the [$central] database connection.",
                    actual: $exception->getMessage(),
                );
            }

            self::assertTrue($schema->hasTable('trf_spaces'));
            self::assertSame(1, $database->table('migrations')->where(column: 'migration', operator: $migration)->count());

            $spaces = $database->table('trf_spaces');
            $space = [
                'id' => '590fd07c-489d-472e-8cc7-86d86ea7aac3',
                'seller_namespace' => 'commerce',
                'seller_type' => 'organization',
                'seller_external_id' => 'seller-1',
                'environment' => 'test',
                'namespace' => 'acme',
                'space_key' => 'workspaces',
            ];
            self::assertTrue($spaces->insert($space));
            self::assertSame(0, $spaces->where('id', $space['id'])->value('policy_epoch'));

            try {
                $database->table('trf_spaces')->insert(array_replace($space, [
                    'id' => 'd6625e19-dbec-4fac-adef-91cc5e27ee51',
                ]));
                self::fail('A duplicate seller, environment, namespace and key was accepted.');
            } catch (QueryException $e) {
                self::assertSame('23505', (string) $e->getCode());
            }
        } finally {
            $exit = Artisan::call('migrate:rollback', $options);
            self::assertSame(0, $exit, Artisan::output());
        }

        self::assertFalse($schema->hasTable('trf_spaces'));
        self::assertSame(0, $database->table('migrations')->where(column: 'migration', operator: $migration)->count());
        self::assertSame(1, $database->scalar("SELECT count(*) FROM pg_extension WHERE extname = 'btree_gist'"));
    }

    /** @return array<string, array{?string, string, string, bool}> */
    public static function centralConnectionNames(): array
    {
        return [
            'custom connection' => ['central', 'central', 'pgsql', false],
            'null uses named pgsql' => [null, 'pgsql', 'tariffler_alias', false],
            'pgsql with direct endpoint' => ['pgsql', 'pgsql', 'tariffler_alias', true],
        ];
    }
}
