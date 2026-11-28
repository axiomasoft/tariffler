<?php

declare(strict_types=1);

namespace Tariffler\Tests\Postgres;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use LogicException;
use Orchestra\Testbench\TestCase;
use Tariffler\Core\TarifflerServiceProvider;

final class SpaceMigrationTest extends TestCase
{
    protected function getPackageProviders($app): array
    {
        return [TarifflerServiceProvider::class];
    }

    public function test_space_migration_runs_once_in_the_central_ledger_and_rolls_back(): void
    {
        self::assertSame('pgsql', Config::string('database.default'));
        Config::set('database.connections.tariffler_test', Config::array('database.connections.pgsql'));
        Config::set('tariffler.connection', 'tariffler_test');
        Config::set('database.default', 'sqlite');

        $database = DB::connection('tariffler_test');
        $schema = $database->getSchemaBuilder();
        $options = ['--database' => 'tariffler_test', '--force' => true];
        $migration = '2026_11_28_000000_create_trf_spaces_table';
        self::assertSame(1, $database->scalar('SELECT 1'));
        self::assertFalse($schema->hasTable('trf_spaces'));

        foreach (['tenant_a', 'tenant_b'] as $tenant) {
            $tenantSchema = 'tariffler_'.bin2hex(random_bytes(8));
            $database->statement("CREATE SCHEMA $tenantSchema");

            try {
                Config::set(key: "database.connections.$tenant", value: array_replace(
                    Config::array('database.connections.pgsql'),
                    ['search_path' => $tenantSchema],
                ));
                $exit = Artisan::call(command: 'migrate', parameters: ['--database' => $tenant, '--force' => true]);
                self::assertSame(expected: 0, actual: $exit, message: Artisan::output());

                $tenantDatabase = DB::connection($tenant);
                self::assertFalse($tenantDatabase->getSchemaBuilder()->hasTable('trf_spaces'));
                self::assertSame(0, $tenantDatabase->table('migrations')->where(column: 'migration', operator: $migration)->count());
                self::assertFalse($schema->hasTable('trf_spaces'));
            } finally {
                DB::purge($tenant);
                $database->statement("DROP SCHEMA $tenantSchema CASCADE");
            }
        }

        $exit = Artisan::call('migrate', $options);
        self::assertSame(0, $exit, Artisan::output());
        try {
            self::assertTrue($schema->hasTable('trf_spaces'));
            self::assertSame(1, $database->scalar("SELECT count(*) FROM pg_extension WHERE extname = 'btree_gist'"));

            $exit = Artisan::call(command: 'migrate', parameters: $options);
            self::assertSame(0, $exit, Artisan::output());
            self::assertSame(1, $database->table('migrations')->where(column: 'migration', operator: $migration)->count());

            try {
                Artisan::call(command: 'migrate:rollback', parameters: ['--database' => 'pgsql', '--force' => true]);
                self::fail('Rollback through another connection to the same database was accepted.');
            } catch (LogicException $exception) {
                self::assertSame(
                    expected: 'Tariffler rollback must use the [tariffler_test] database connection.',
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
                'namespace' => 'edufy',
                'space_key' => 'schools',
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
}
