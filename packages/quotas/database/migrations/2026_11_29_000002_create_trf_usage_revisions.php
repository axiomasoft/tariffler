<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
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

        $this->sql(<<<'SQL'
            CREATE TABLE {trf_usage_revisions} (
                space_id uuid NOT NULL,
                id uuid NOT NULL,
                source_ref jsonb NOT NULL,
                fact_id text NOT NULL CHECK (fact_id <> ''),
                revision bigint NOT NULL CHECK (revision > 0),
                predecessor_id uuid,
                predecessor_digest text,
                reservation_id uuid,
                snapshot_id uuid NOT NULL,
                work_ref text,
                attempt_ref text,
                meter_id uuid NOT NULL,
                unit text NOT NULL CHECK (unit <> ''),
                quantity numeric(38,0) NOT NULL CHECK (quantity >= 0),
                physical_breakdown jsonb NOT NULL,
                started_at timestamptz NOT NULL,
                ended_at timestamptz NOT NULL CHECK (ended_at > started_at),
                evidence_ref jsonb NOT NULL,
                reason_ref jsonb,
                digest text NOT NULL CHECK (digest ~ '^[0-9a-f]{64}$'),
                result_body jsonb NOT NULL,
                recorded_at timestamptz NOT NULL DEFAULT clock_timestamp(),
                PRIMARY KEY (space_id, id),
                UNIQUE (space_id, source_ref, fact_id, revision),
                UNIQUE (space_id, id, source_ref, fact_id),
                FOREIGN KEY (space_id, predecessor_id, source_ref, fact_id)
                    REFERENCES {trf_usage_revisions}(space_id, id, source_ref, fact_id),
                FOREIGN KEY (space_id, reservation_id) REFERENCES {trf_reservations}(space_id, id),
                FOREIGN KEY (space_id, snapshot_id) REFERENCES {trf_decision_snapshots}(space_id, id),
                FOREIGN KEY (space_id, meter_id) REFERENCES {trf_meters}(space_id, id),
                CHECK ((revision = 1 AND num_nonnulls(predecessor_id, predecessor_digest, reason_ref) = 0)
                    OR (revision > 1 AND num_nonnulls(predecessor_id, predecessor_digest, reason_ref) = 3)),
                CHECK (reservation_id IS NULL OR (work_ref IS NOT NULL AND attempt_ref IS NOT NULL))
            )
            SQL,
            <<<'SQL'
            CREATE UNIQUE INDEX {trf_usage_predecessor} ON {trf_usage_revisions} (space_id, predecessor_id)
                WHERE predecessor_id IS NOT NULL
            SQL,
            <<<'SQL'
            CREATE UNIQUE INDEX {trf_usage_initial_reservation} ON {trf_usage_revisions} (space_id, reservation_id)
                WHERE revision = 1 AND reservation_id IS NOT NULL
            SQL,
            <<<'SQL'
            CREATE TABLE {trf_usage_allocations} (
                space_id uuid NOT NULL,
                id uuid NOT NULL,
                usage_revision_id uuid NOT NULL,
                slice_key text NOT NULL,
                kind text NOT NULL CHECK (kind IN ('included', 'billable', 'unresolved')),
                quantity numeric(38,0) NOT NULL CHECK (quantity >= 0),
                reservation_part_id uuid,
                pool_id uuid,
                grant_id uuid,
                binding_window_id uuid,
                consent_window_id uuid,
                basis_ref jsonb,
                payer_ref jsonb,
                reason text,
                PRIMARY KEY (space_id, id),
                UNIQUE (space_id, id, usage_revision_id),
                UNIQUE (space_id, usage_revision_id, slice_key, kind),
                FOREIGN KEY (space_id, usage_revision_id) REFERENCES {trf_usage_revisions}(space_id, id),
                FOREIGN KEY (space_id, reservation_part_id) REFERENCES {trf_reservation_parts}(space_id, id),
                FOREIGN KEY (space_id, pool_id) REFERENCES {trf_pool_balances}(space_id, pool_id),
                FOREIGN KEY (space_id, pool_id, grant_id) REFERENCES {trf_grants}(space_id, pool_id, id),
                FOREIGN KEY (space_id, pool_id, binding_window_id) REFERENCES {trf_binding_windows}(space_id, pool_id, id),
                FOREIGN KEY (space_id, consent_window_id) REFERENCES {trf_consent_windows}(space_id, id),
                CHECK (kind <> 'included' OR (pool_id IS NOT NULL AND basis_ref IS NOT NULL)),
                CHECK (kind <> 'billable' OR (consent_window_id IS NOT NULL AND basis_ref IS NOT NULL AND payer_ref IS NOT NULL)),
                CHECK (kind <> 'unresolved' OR reason IS NOT NULL)
            )
            SQL,
            <<<'SQL'
            CREATE INDEX {trf_usage_allocation_basis} ON {trf_usage_allocations} (space_id, basis_ref, payer_ref, usage_revision_id)
            SQL,
            <<<'SQL'
            CREATE TABLE {trf_resolutions} (
                space_id uuid NOT NULL,
                id uuid NOT NULL,
                allocation_id uuid NOT NULL,
                usage_revision_id uuid NOT NULL,
                resolution_ref text NOT NULL,
                source_ref jsonb NOT NULL,
                quantity numeric(38,0) NOT NULL CHECK (quantity > 0),
                disposition text NOT NULL CHECK (disposition = 'platform_absorbed'),
                reason_ref jsonb NOT NULL,
                evidence_ref jsonb NOT NULL,
                evidence_digest text NOT NULL CHECK (evidence_digest ~ '^[0-9a-f]{64}$'),
                reviewer_ref jsonb NOT NULL,
                decided_at timestamptz NOT NULL DEFAULT clock_timestamp(),
                PRIMARY KEY (space_id, id),
                UNIQUE (space_id, resolution_ref),
                UNIQUE (space_id, allocation_id),
                FOREIGN KEY (space_id, allocation_id, usage_revision_id) REFERENCES {trf_usage_allocations}(space_id, id, usage_revision_id),
                FOREIGN KEY (space_id, usage_revision_id) REFERENCES {trf_usage_revisions}(space_id, id)
            )
            SQL,
            <<<'SQL'
            ALTER TABLE {trf_movements}
                ADD CONSTRAINT {trf_movement_usage_revision}
                FOREIGN KEY (space_id, usage_revision_id) REFERENCES {trf_usage_revisions}(space_id, id)
            SQL);

        $this->sql(<<<'SQL'
            CREATE FUNCTION {trf_check_usage_split}() RETURNS trigger LANGUAGE plpgsql AS $$
            DECLARE
                fact_revision uuid;
                fact_quantity numeric;
                allocated numeric;
            BEGIN
                IF TG_ARGV[0] = 'revision' THEN
                    fact_revision := NEW.id;
                ELSE
                    fact_revision := NEW.usage_revision_id;
                END IF;
                SELECT quantity INTO STRICT fact_quantity
                    FROM {trf_usage_revisions} WHERE space_id = NEW.space_id AND id = fact_revision;
                SELECT coalesce(sum(quantity), 0) INTO allocated
                    FROM {trf_usage_allocations} WHERE space_id = NEW.space_id AND usage_revision_id = fact_revision;
                IF allocated <> fact_quantity THEN
                    RAISE EXCEPTION 'Tariffler usage allocation must equal the full fact quantity' USING ERRCODE = '23514';
                END IF;
                RETURN NULL;
            END;
            $$
            SQL,
            <<<'SQL'
            CREATE CONSTRAINT TRIGGER {trf_usage_revision_split} AFTER INSERT ON {trf_usage_revisions}
                DEFERRABLE INITIALLY DEFERRED FOR EACH ROW EXECUTE FUNCTION {trf_check_usage_split}('revision')
            SQL,
            <<<'SQL'
            CREATE CONSTRAINT TRIGGER {trf_usage_allocation_split} AFTER INSERT ON {trf_usage_allocations}
                DEFERRABLE INITIALLY DEFERRED FOR EACH ROW EXECUTE FUNCTION {trf_check_usage_split}('allocation')
            SQL,
            <<<'SQL'
            CREATE FUNCTION {trf_usage_append_only}() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                RAISE EXCEPTION 'Tariffler usage history is append-only' USING ERRCODE = '55000';
            END;
            $$
            SQL);

        foreach (['usage_revisions', 'usage_allocations', 'resolutions', 'decision_snapshots', 'reservation_parts'] as $table) {
            $this->sql("CREATE TRIGGER {trf_{$table}_immutable} BEFORE UPDATE OR DELETE OR TRUNCATE ON {trf_{$table}}
                FOR EACH STATEMENT EXECUTE FUNCTION {trf_usage_append_only}()");
        }
    }

    public function down(): void
    {
        if (! $this->shouldRun()) {
            throw new LogicException('Tariffler rollback must use the central database connection.');
        }

        $this->sql(<<<'SQL'
            ALTER TABLE {trf_movements} DROP CONSTRAINT {trf_movement_usage_revision}
            SQL,
            'DROP TRIGGER {trf_decision_snapshots_immutable} ON {trf_decision_snapshots}',
            'DROP TRIGGER {trf_reservation_parts_immutable} ON {trf_reservation_parts}',
            'DROP TABLE {trf_resolutions}, {trf_usage_allocations}, {trf_usage_revisions}',
            'DROP FUNCTION {trf_check_usage_split}(), {trf_usage_append_only}()');
    }

    private function sql(string ...$statements): void
    {
        $database = CentralConnection::database(direct: str_ends_with(DB::getDefaultConnection(), '::direct'));
        $grammar = $database->getQueryGrammar();
        foreach ($statements as $statement) {
            $database->statement(preg_replace_callback(
                '/\{(trf_[a-z_]+)\}/',
                static fn (array $match): string => $grammar->wrapTable($match[1]),
                $statement,
            ) ?? throw new LogicException('Could not wrap usage SQL identifiers.'));
        }
    }
};
