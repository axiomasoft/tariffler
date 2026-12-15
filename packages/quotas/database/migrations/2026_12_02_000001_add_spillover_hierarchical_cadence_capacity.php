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

        $this->sql($this->database(), <<<'SQL'
            DO $$
            DECLARE binding_fk name;
            BEGIN
                SELECT conname INTO STRICT binding_fk FROM pg_constraint WHERE contype = 'f'
                    AND conrelid = '{trf_pool_binding_pools}'::regclass AND confrelid = '{trf_pool_bindings}'::regclass;
                EXECUTE format('ALTER TABLE %s DROP CONSTRAINT %I', '{trf_pool_binding_pools}'::regclass, binding_fk);
            END $$;
            SQL,
            <<<'SQL'
            ALTER TABLE {trf_pool_bindings} ADD CONSTRAINT {trf_binding_meter_unique} UNIQUE (space_id,id,meter_id);
            SQL,
            <<<'SQL'
            ALTER TABLE {trf_pool_binding_pools} ADD CONSTRAINT {trf_chain_binding_fk}
                FOREIGN KEY (space_id,binding_id,meter_id) REFERENCES {trf_pool_bindings}(space_id,id,meter_id) ON DELETE RESTRICT;
            SQL,
            <<<'SQL'
            CREATE FUNCTION {trf_chain_fill_meter}() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                SELECT meter_id INTO NEW.meter_id FROM {trf_pool_bindings} WHERE space_id = NEW.space_id AND id = NEW.binding_id;
                RETURN NEW;
            END $$;
            SQL,
            <<<'SQL'
            CREATE TRIGGER {trf_chain_fill_meter_tg} BEFORE INSERT ON {trf_pool_binding_pools}
                FOR EACH ROW WHEN (NEW.meter_id IS NULL) EXECUTE FUNCTION {trf_chain_fill_meter}();
            SQL,
            <<<'SQL'
            ALTER TABLE {trf_pool_binding_pools} ADD COLUMN rank integer, ADD COLUMN role varchar(24),
                ADD COLUMN sublimit_key text, ADD COLUMN created_at timestamptz NOT NULL DEFAULT now();
            SQL,
            <<<'SQL'
            UPDATE {trf_pool_binding_pools} SET rank = priority + 1,
                role = CASE WHEN priority = 0 THEN 'primary_included' ELSE 'secondary_topup' END;
            SQL,
            <<<'SQL'
            ALTER TABLE {trf_pool_binding_pools} DROP COLUMN priority,
                ALTER COLUMN rank SET NOT NULL, ALTER COLUMN role SET NOT NULL,
                ADD PRIMARY KEY (space_id, binding_id, rank),
                ADD CHECK (rank >= 1 AND role IN ('primary_included', 'secondary_topup') AND ((role = 'primary_included') = (rank = 1)));
            SQL,
            <<<'SQL'
            UPDATE {trf_pool_binding_pools} AS p SET sublimit_key = b.sublimit_key FROM {trf_pool_bindings} AS b
                WHERE p.space_id = b.space_id AND p.binding_id = b.id AND p.rank = 1;
            SQL,
            <<<'SQL'
            INSERT INTO {trf_pool_binding_pools} (space_id, binding_id, rank, role, pool_id, meter_id, sublimit_key)
                SELECT space_id, id, 1, 'primary_included', pool_id, meter_id, sublimit_key FROM {trf_pool_bindings}
                ON CONFLICT DO NOTHING;
            SQL,
            <<<'SQL'
            CREATE UNIQUE INDEX {trf_pool_binding_pools_single_primary_idx} ON {trf_pool_binding_pools} (space_id, binding_id) WHERE role = 'primary_included';
            SQL,
            <<<'SQL'
            CREATE FUNCTION {trf_require_primary}(s uuid, b uuid) RETURNS void LANGUAGE plpgsql AS $$
            BEGIN
                IF EXISTS (SELECT 1 FROM {trf_pool_bindings} WHERE space_id = s AND id = b AND upper_inf(known))
                    AND NOT EXISTS (SELECT 1 FROM {trf_pool_binding_pools} WHERE space_id = s AND binding_id = b AND rank = 1) THEN
                    RAISE EXCEPTION 'A binding requires a primary included pool' USING ERRCODE = '23514';
                END IF;
            END $$;
            SQL,
            <<<'SQL'
            CREATE FUNCTION {trf_check_binding_primary}() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                IF TG_OP <> 'DELETE' THEN PERFORM {trf_require_primary}(NEW.space_id, NEW.id); END IF;
                RETURN NULL;
            END $$;
            SQL,
            <<<'SQL'
            CREATE FUNCTION {trf_check_chain_primary}() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                IF TG_OP <> 'INSERT' THEN PERFORM {trf_require_primary}(OLD.space_id, OLD.binding_id); END IF;
                IF TG_OP <> 'DELETE' THEN PERFORM {trf_require_primary}(NEW.space_id, NEW.binding_id); END IF;
                RETURN NULL;
            END $$;
            SQL,
            <<<'SQL'
            CREATE CONSTRAINT TRIGGER {trf_pool_binding_require_primary_tg} AFTER INSERT OR UPDATE OR DELETE ON {trf_pool_bindings}
                DEFERRABLE INITIALLY DEFERRED FOR EACH ROW EXECUTE FUNCTION {trf_check_binding_primary}();
            SQL,
            <<<'SQL'
            CREATE CONSTRAINT TRIGGER {trf_pool_binding_pools_require_primary_tg} AFTER INSERT OR UPDATE OR DELETE ON {trf_pool_binding_pools}
                DEFERRABLE INITIALLY DEFERRED FOR EACH ROW EXECUTE FUNCTION {trf_check_chain_primary}();
            SQL,
            <<<'SQL'
            ALTER TABLE {trf_pool_bindings} ADD COLUMN scope_mode varchar(24) NOT NULL DEFAULT 'exact_leaf'
                CHECK (scope_mode IN ('exact_leaf','ancestor_hop'));
            SQL,
            <<<'SQL'
            ALTER TABLE {trf_pool_bindings} ADD CONSTRAINT {trf_ancestor_sublimit_unique} EXCLUDE USING gist (space_id WITH =, pool_id WITH =, scope_ref WITH =,
                sublimit_key WITH =, valid WITH &&, known WITH &&) WHERE (scope_mode = 'ancestor_hop');
            SQL,
            <<<'SQL'
            CREATE FUNCTION {trf_keep_scope_mode}() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                IF OLD.scope_mode <> NEW.scope_mode THEN RAISE EXCEPTION 'Binding scope mode is immutable' USING ERRCODE = '23514'; END IF;
                RETURN NEW;
            END $$;
            SQL,
            <<<'SQL'
            CREATE TRIGGER {trf_binding_scope_mode_tg} BEFORE UPDATE OF scope_mode ON {trf_pool_bindings}
                FOR EACH ROW EXECUTE FUNCTION {trf_keep_scope_mode}();
            SQL,
            <<<'SQL'
            ALTER TABLE {trf_binding_windows} ADD COLUMN ancestor boolean NOT NULL DEFAULT false;
            SQL,
            <<<'SQL'
            ALTER TABLE {trf_reservation_parts} ADD COLUMN rank integer CHECK (rank >= 1),
                ADD COLUMN role varchar(24) CHECK (role IN ('primary_included','secondary_topup','overage_consent')),
                ADD COLUMN grant_expires_at timestamptz, ADD COLUMN grant_version text,
                ADD COLUMN ancestor_binding_window_ids jsonb NOT NULL DEFAULT '[]' CHECK (jsonb_typeof(ancestor_binding_window_ids) = 'array');
            SQL,
            <<<'SQL'
            CREATE TABLE {trf_capacity_holds} (
                id uuid PRIMARY KEY,
                space_id uuid NOT NULL,
                pool_id uuid NOT NULL,
                holder_ref text NOT NULL,
                operation_key varchar(191) NOT NULL,
                amount_minor numeric(38,0) NOT NULL CHECK (amount_minor > 0),
                version bigint NOT NULL DEFAULT 1 CHECK (version >= 1),
                state varchar(16) NOT NULL CHECK (state IN ('held','released')),
                released_operation_key varchar(191),
                created_at timestamptz NOT NULL DEFAULT now(),
                released_at timestamptz,
                UNIQUE (space_id, pool_id, holder_ref, operation_key),
                FOREIGN KEY (space_id, pool_id) REFERENCES {trf_pools}(space_id,id),
                CHECK ((state = 'released') = (released_at IS NOT NULL)),
                CHECK ((state = 'released') = (released_operation_key IS NOT NULL))
            );
            SQL);
    }

    public function down(): void
    {
        if (! $this->shouldRun()) {
            throw new LogicException('Tariffler rollback must use the central database connection.');
        }

        $this->sql($this->database(), <<<'SQL'
            DROP TRIGGER {trf_chain_fill_meter_tg} ON {trf_pool_binding_pools};
            SQL,
            <<<'SQL'
            DROP FUNCTION {trf_chain_fill_meter}();
            SQL,
            <<<'SQL'
            ALTER TABLE {trf_pool_binding_pools} DROP CONSTRAINT {trf_chain_binding_fk},
                ADD FOREIGN KEY (space_id,binding_id) REFERENCES {trf_pool_bindings}(space_id,id) ON DELETE CASCADE;
            SQL,
            <<<'SQL'
            ALTER TABLE {trf_pool_bindings} DROP CONSTRAINT {trf_binding_meter_unique};
            SQL,
            <<<'SQL'
            DROP TABLE {trf_capacity_holds};
            SQL,
            <<<'SQL'
            ALTER TABLE {trf_binding_windows} DROP COLUMN ancestor;
            SQL,
            <<<'SQL'
            ALTER TABLE {trf_reservation_parts} DROP COLUMN rank, DROP COLUMN role, DROP COLUMN grant_expires_at,
                DROP COLUMN grant_version, DROP COLUMN ancestor_binding_window_ids;
            SQL,
            <<<'SQL'
            DROP TRIGGER {trf_binding_scope_mode_tg} ON {trf_pool_bindings};
            SQL,
            <<<'SQL'
            DROP FUNCTION {trf_keep_scope_mode}();
            SQL,
            <<<'SQL'
            ALTER TABLE {trf_pool_bindings} DROP CONSTRAINT {trf_ancestor_sublimit_unique}, DROP COLUMN scope_mode;
            SQL,
            <<<'SQL'
            DROP TRIGGER {trf_pool_binding_require_primary_tg} ON {trf_pool_bindings};
            SQL,
            <<<'SQL'
            DROP TRIGGER {trf_pool_binding_pools_require_primary_tg} ON {trf_pool_binding_pools};
            SQL,
            <<<'SQL'
            DROP FUNCTION {trf_check_chain_primary}(), {trf_check_binding_primary}(), {trf_require_primary}(uuid,uuid);
            SQL,
            <<<'SQL'
            ALTER TABLE {trf_pool_binding_pools} ADD COLUMN priority integer;
            SQL,
            <<<'SQL'
            UPDATE {trf_pool_binding_pools} SET priority = rank - 1;
            SQL,
            <<<'SQL'
            ALTER TABLE {trf_pool_binding_pools} DROP COLUMN rank, DROP COLUMN role, DROP COLUMN sublimit_key, DROP COLUMN created_at,
                ALTER COLUMN priority SET NOT NULL, ADD PRIMARY KEY (space_id,binding_id,priority), ADD CHECK (priority >= 0);
            SQL,
            <<<'SQL'
            CREATE INDEX {trf_pool_binding_pools_lookup} ON {trf_pool_binding_pools} (space_id,binding_id,priority,pool_id);
            SQL);
    }

    private function database(): PostgresConnection
    {
        return CentralConnection::database(direct: str_ends_with(DB::getDefaultConnection(), '::direct'));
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
