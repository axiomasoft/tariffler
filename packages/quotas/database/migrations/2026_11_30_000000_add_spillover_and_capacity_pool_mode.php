<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\PostgresConnection;
use Illuminate\Support\Facades\DB;
use Tariffler\Core\Database\CentralConnection;

return new class extends Migration
{
    public function shouldRun(): bool
    {
        $central = CentralConnection::name();

        return in_array(DB::getDefaultConnection(), [$central, $central.'::direct'], true);
    }

    public function up(): void
    {
        if (! $this->shouldRun()) {
            return;
        }

        $database = $this->database();
        $this->dropCheckContaining($database, 'trf_pools', 'finite_grants');
        $this->dropCheckContaining($database, 'trf_pool_balances', 'finite_grants');

        $this->sql($database, <<<'SQL'
            CREATE TABLE {trf_pool_binding_pools} (
                space_id uuid NOT NULL,
                binding_id uuid NOT NULL,
                priority integer NOT NULL CHECK (priority >= 0),
                pool_id uuid NOT NULL,
                meter_id uuid NOT NULL,
                PRIMARY KEY (space_id, binding_id, priority),
                UNIQUE (space_id, binding_id, pool_id),
                FOREIGN KEY (space_id, binding_id) REFERENCES {trf_pool_bindings}(space_id, id) ON DELETE CASCADE,
                FOREIGN KEY (space_id, pool_id, meter_id) REFERENCES {trf_pools}(space_id, id, meter_id)
            );
            SQL,
            <<<'SQL'
            CREATE INDEX {trf_pool_binding_pools_lookup} ON {trf_pool_binding_pools} (space_id, binding_id, priority, pool_id);
            SQL,
            <<<'SQL'
            ALTER TABLE {trf_pools} ADD CONSTRAINT {trf_pools_mode_check}
                CHECK (mode IN ('finite_grants', 'unlimited', 'seats', 'capacity'));
            SQL,
            <<<'SQL'
            ALTER TABLE {trf_pool_balances} ADD CONSTRAINT {trf_pool_balances_mode_check}
                CHECK (
                    (mode = 'unlimited' AND granted IS NULL AND expired = 0)
                    OR (mode = 'finite_grants' AND granted IS NOT NULL AND granted >= held + used + expired)
                    OR (mode IN ('seats', 'capacity') AND granted IS NOT NULL AND expired = 0 AND granted >= held + used)
                );
            SQL);
    }

    public function down(): void
    {
        if (! $this->shouldRun()) {
            throw new LogicException('Tariffler rollback must use the central database connection.');
        }

        $database = $this->database();
        $this->dropCheckContaining($database, 'trf_pool_balances', 'finite_grants');
        $this->dropCheckContaining($database, 'trf_pools', 'finite_grants');

        $this->sql($database, <<<'SQL'
            ALTER TABLE {trf_pools} ADD CHECK (mode IN ('finite_grants', 'unlimited', 'seats'));
            SQL,
            <<<'SQL'
            ALTER TABLE {trf_pool_balances} ADD CHECK (
                (mode = 'unlimited' AND granted IS NULL AND expired = 0)
                OR (mode = 'finite_grants' AND granted IS NOT NULL AND granted >= held + used + expired)
                OR (mode = 'seats' AND granted IS NOT NULL AND expired = 0 AND granted >= held + used)
            );
            SQL,
            <<<'SQL'
            DROP TABLE {trf_pool_binding_pools};
            SQL);
    }

    private function database(): PostgresConnection
    {
        return CentralConnection::database(direct: str_ends_with(DB::getDefaultConnection(), '::direct'));
    }

    private function dropCheckContaining(PostgresConnection $database, string $table, string $needle): void
    {
        $grammar = $database->getQueryGrammar();
        $wrapped = $grammar->wrapTable($table);
        /** @var list<stdClass&object{conname: string}> $constraints */
        $constraints = $database->select(
            "SELECT conname FROM pg_constraint WHERE conrelid = (?)::regclass AND contype = 'c' AND pg_get_constraintdef(oid) LIKE ?",
            [$wrapped, '%'.$needle.'%'],
        );
        foreach ($constraints as $constraint) {
            $database->statement("ALTER TABLE $wrapped DROP CONSTRAINT ".$grammar->wrap($constraint->conname));
        }
    }

    private function sql(PostgresConnection $database, string ...$statements): void
    {
        $grammar = $database->getQueryGrammar();
        foreach ($statements as $statement) {
            $sql = preg_replace_callback(
                '/\{(trf_[a-z_]+)\}/',
                static fn (array $match): string => $grammar->wrapTable($match[1]),
                $statement,
            ) ?? throw new LogicException('Could not wrap quota SQL identifiers.');
            $database->statement($sql);
        }
    }
};
