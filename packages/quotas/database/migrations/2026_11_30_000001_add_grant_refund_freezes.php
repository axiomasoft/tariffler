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
        $this->dropCheckContaining($database, 'trf_grants', 'held + used + expired');
        $this->dropCheckContaining($database, 'trf_pool_balances', 'finite_grants');

        $this->sql($database, <<<'SQL'
            ALTER TABLE {trf_grants}
                ADD COLUMN frozen numeric(38,0) NOT NULL DEFAULT 0 CHECK (frozen >= 0),
                ADD CONSTRAINT {trf_grants_balance_check} CHECK (granted >= held + used + expired + frozen);
            SQL,
            <<<'SQL'
            ALTER TABLE {trf_pool_balances}
                ADD COLUMN frozen numeric(38,0) NOT NULL DEFAULT 0 CHECK (frozen >= 0),
                ADD CONSTRAINT {trf_pool_balances_mode_check} CHECK (
                    (mode = 'unlimited' AND granted IS NULL AND expired = 0 AND frozen = 0)
                    OR (mode = 'finite_grants' AND granted IS NOT NULL AND granted >= held + used + expired + frozen)
                    OR (mode IN ('seats', 'capacity') AND granted IS NOT NULL AND expired = 0 AND frozen = 0 AND granted >= held + used)
                );
            SQL,
            <<<'SQL'
            ALTER TABLE {trf_movements}
                ADD COLUMN delta_frozen numeric(38,0) NOT NULL DEFAULT 0;
            SQL,
            <<<'SQL'
            CREATE TABLE {trf_grant_freezes} (
                space_id uuid NOT NULL REFERENCES {trf_spaces}(id),
                id uuid NOT NULL,
                pool_id uuid NOT NULL,
                grant_id uuid NOT NULL,
                effective_grant_id uuid NOT NULL,
                operation_key text NOT NULL CHECK (operation_key <> ''),
                amount_minor numeric(38,0) NOT NULL CHECK (amount_minor > 0),
                state text NOT NULL CHECK (state IN ('frozen', 'committed', 'released')),
                reissued_grant_id uuid,
                reason text NOT NULL CHECK (reason <> ''),
                evidence_ref jsonb NOT NULL,
                source_ref jsonb NOT NULL,
                source_key text GENERATED ALWAYS AS ({trf_ref_key}(source_ref)) STORED NOT NULL,
                created_at timestamptz NOT NULL,
                resolved_at timestamptz,
                PRIMARY KEY (space_id, id),
                UNIQUE (space_id, source_key, operation_key),
                FOREIGN KEY (space_id, pool_id, grant_id) REFERENCES {trf_grants}(space_id, pool_id, id),
                FOREIGN KEY (space_id, pool_id, effective_grant_id) REFERENCES {trf_grants}(space_id, pool_id, id),
                FOREIGN KEY (space_id, pool_id, reissued_grant_id) REFERENCES {trf_grants}(space_id, pool_id, id),
                CHECK ((state = 'frozen' AND resolved_at IS NULL AND reissued_grant_id IS NULL)
                    OR (state IN ('committed', 'released') AND resolved_at IS NOT NULL))
            );
            SQL,
            <<<'SQL'
            CREATE INDEX {trf_grant_freezes_grant} ON {trf_grant_freezes} (space_id, effective_grant_id, state, id);
            SQL);
    }

    public function down(): void
    {
        if (! $this->shouldRun()) {
            throw new LogicException('Tariffler rollback must use the central database connection.');
        }

        $database = $this->database();
        $this->dropCheckContaining($database, 'trf_pool_balances', 'finite_grants');
        $this->dropCheckContaining($database, 'trf_grants', 'held + used + expired');

        $this->sql($database, <<<'SQL'
            DROP TABLE {trf_grant_freezes};
            SQL,
            <<<'SQL'
            ALTER TABLE {trf_movements} DROP COLUMN delta_frozen;
            SQL,
            <<<'SQL'
            ALTER TABLE {trf_pool_balances}
                DROP COLUMN frozen,
                ADD CONSTRAINT {trf_pool_balances_mode_check} CHECK (
                    (mode = 'unlimited' AND granted IS NULL AND expired = 0)
                    OR (mode = 'finite_grants' AND granted IS NOT NULL AND granted >= held + used + expired)
                    OR (mode IN ('seats', 'capacity') AND granted IS NOT NULL AND expired = 0 AND granted >= held + used)
                );
            SQL,
            <<<'SQL'
            ALTER TABLE {trf_grants}
                DROP COLUMN frozen,
                ADD CHECK (granted >= held + used + expired);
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
