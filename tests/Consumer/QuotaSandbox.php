<?php

declare(strict_types=1);

namespace Tariffler\Tests\Consumer;

use Illuminate\Database\PostgresConnection;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Packman\Extensions\Contracts\Persistence\WithSchema;
use Packman\Plugins\Contracts\Registry\PluginInspector;
use Packman\Schema\Contracts\Migration\SchemaSets;
use Psr\Clock\ClockInterface;
use RuntimeException;
use Tariffler\Core\Database\CentralConnection;

final class QuotaSandbox
{
    private readonly string $schema;

    private readonly array $postgres;

    private readonly mixed $central;

    private bool $opened = false;

    public function __construct(?string $schema = null)
    {
        $this->schema = $schema ?? 'quota_consumer_'.bin2hex(random_bytes(8));
        if (preg_match('/\Aquota_consumer_[0-9a-f]{16}\z/', $this->schema) !== 1) {
            throw new InvalidArgumentException('Expected a disposable quota schema.');
        }
        $this->postgres = Config::array('database.connections.pgsql');
        $this->central = Config::get('tariffler.connection');
    }

    public function open(bool $freezeClock = true): void
    {
        $connection = DB::connection('pgsql');
        $connection->statement('CREATE EXTENSION IF NOT EXISTS btree_gist WITH SCHEMA public');
        $connection->statement("CREATE SCHEMA $this->schema");
        $this->resume();
        self::migrate('migrate');

        if (! $freezeClock) {
            return;
        }
        // The journal obtains its time from PostgreSQL. Only this fixture's search path
        // resolves the clock below, and each of its two connections carries the same time.
        foreach (['clock_timestamp', 'statement_timestamp'] as $function) {
            $this->connection()->unprepared(<<<SQL
                CREATE FUNCTION $this->schema.$function() RETURNS timestamptz
                LANGUAGE sql VOLATILE AS \$\$
                    SELECT current_setting('tariffler_fixture.now')::timestamptz
                \$\$
                SQL);
        }
    }

    public function schema(): string
    {
        return $this->schema;
    }

    public function resume(): void
    {
        $this->attach();
        $this->opened = true;
    }

    public function attach(): void
    {
        DB::purge('pgsql::direct');
        DB::purge('pgsql');
        Config::set('database.connections.pgsql', array_replace($this->postgres, [
            'search_path' => [$this->schema, 'pg_catalog', 'public'],
            'prefix' => 'e35_',
            'timezone' => 'UTC',
            'direct' => ['host' => $this->postgres['host']],
        ]));
        Config::set('tariffler.connection', null);
    }

    public function tables(): array
    {
        return $this->connection()->getSchemaBuilder()->getTableListing($this->schema, schemaQualified: false);
    }

    public function sync(ClockInterface $clock): void
    {
        foreach ([$this->connection(), $this->connection(direct: true)] as $connection) {
            $connection->selectOne("SELECT set_config('tariffler_fixture.now', ?, false)", [$clock->now()->format('Y-m-d\TH:i:s.uP')], false);
        }
    }

    public function connection(bool $direct = false): PostgresConnection
    {
        return CentralConnection::database($direct);
    }

    public function close(): void
    {
        if (! $this->opened) {
            return;
        }
        try {
            $connection = $this->connection();
            if ($connection->getSchemaBuilder()->hasTable($this->schema.'.migrations')) {
                self::migrate('migrate:reset');
                $connection->getSchemaBuilder()->drop('migrations');
            }
            $connection->statement("DROP FUNCTION IF EXISTS $this->schema.clock_timestamp()");
            $connection->statement("DROP FUNCTION IF EXISTS $this->schema.statement_timestamp()");
            $connection->statement("DROP SCHEMA $this->schema");
        } finally {
            DB::purge('pgsql::direct');
            DB::purge('pgsql');
            Config::set('database.connections.pgsql', $this->postgres);
            Config::set('tariffler.connection', $this->central);
            $this->opened = false;
        }
    }

    private static function migrate(string $command): void
    {
        $app = app();
        $paths = [];
        if (interface_exists(SchemaSets::class)
            && $app->bound(SchemaSets::class)) {
            foreach ($app->make(SchemaSets::class)->all() as $set) {
                if (in_array('pgsql', $set->drivers, true)) {
                    $paths[] = $set->path;
                }
            }
        } else {
            $inspector = $app->make(PluginInspector::class);
            foreach ($inspector->describe() as $description) {
                if (is_subclass_of($description->class, WithSchema::class)) {
                    $plugin = new ($description->class)();
                    $paths[] = $plugin->migrationPath();
                }
            }
        }

        $migrator = $app->make('migrator');
        $registered = 0;
        foreach (array_unique($paths) as $path) {
            if (! is_dir($path)) {
                throw new RuntimeException("Discovered migration directory does not exist: $path");
            }
            if (! in_array($path, $migrator->paths(), true)) {
                $migrator->path($path);
            }
            $registered++;
        }
        if ($registered === 0) {
            throw new RuntimeException('No Tariffler migration paths were discovered via Packman.');
        }
        if (Artisan::call($command, ['--database' => 'pgsql', '--force' => true]) !== 0) {
            throw new RuntimeException(Artisan::output());
        }
    }
}
