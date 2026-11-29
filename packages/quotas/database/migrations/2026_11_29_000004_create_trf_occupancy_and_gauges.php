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
            ALTER TABLE {trf_stream_windows}
                ADD COLUMN series_revision_digest text CHECK (series_revision_digest ~ '^[0-9a-f]{64}$')
            SQL,
            <<<'SQL'
            CREATE TABLE {trf_seat_allocations} (
                space_id uuid NOT NULL,
                id uuid NOT NULL,
                pool_id uuid NOT NULL,
                member_ref jsonb NOT NULL,
                acquired_at timestamptz NOT NULL,
                released_at timestamptz,
                acquire_key text NOT NULL CHECK (acquire_key <> ''),
                release_key text CHECK (release_key <> ''),
                PRIMARY KEY (space_id, id),
                UNIQUE (space_id, pool_id, id),
                FOREIGN KEY (space_id, pool_id) REFERENCES {trf_pool_balances}(space_id, pool_id),
                CHECK ((released_at IS NULL) = (release_key IS NULL)),
                CHECK (released_at >= acquired_at)
            )
            SQL,
            <<<'SQL'
            CREATE UNIQUE INDEX {trf_seat_active_member} ON {trf_seat_allocations}(space_id, pool_id, member_ref)
                WHERE released_at IS NULL
            SQL,
            <<<'SQL'
            ALTER TABLE {trf_movements} ADD CONSTRAINT {trf_movement_seat}
                FOREIGN KEY (space_id, pool_id, seat_id) REFERENCES {trf_seat_allocations}(space_id, pool_id, id),
                ADD CONSTRAINT {trf_movement_seat_pool}
                CHECK (seat_id IS NULL OR (pool_id IS NOT NULL AND grant_id IS NULL))
            SQL,
            <<<'SQL'
            ALTER TABLE {trf_source_inputs} ADD CONSTRAINT {trf_input_gauge_position}
                UNIQUE (space_id, input_partition, source_seq, gauge_sample_id),
                ADD CONSTRAINT {trf_input_gauge_outcome} CHECK ((outcome = 'gauge') = (gauge_sample_id IS NOT NULL))
            SQL,
            <<<'SQL'
            CREATE TABLE {trf_gauge_samples} (
                space_id uuid NOT NULL,
                id uuid NOT NULL,
                series_ref text NOT NULL CHECK (series_ref <> ''),
                meter_id uuid NOT NULL,
                sample_key text NOT NULL CHECK (sample_key <> ''),
                revision integer NOT NULL CHECK (revision > 0),
                predecessor_id uuid,
                predecessor_digest text,
                input_partition text NOT NULL,
                source_seq numeric(38,0) NOT NULL CHECK (source_seq > 0),
                observation_seq numeric(38,0) NOT NULL CHECK (observation_seq > 0 AND observation_seq <= source_seq),
                event_at timestamptz NOT NULL,
                state text NOT NULL,
                byte_level numeric(38,0),
                correction_ref jsonb,
                digest text NOT NULL CHECK (digest ~ '^[0-9a-f]{64}$'),
                PRIMARY KEY (space_id, id),
                UNIQUE (space_id, series_ref, sample_key, revision),
                UNIQUE (space_id, series_ref, sample_key, event_at, id, digest),
                UNIQUE (space_id, input_partition, source_seq, id),
                FOREIGN KEY (space_id, meter_id) REFERENCES {trf_meters}(space_id, id),
                FOREIGN KEY (space_id, series_ref, sample_key, event_at, predecessor_id, predecessor_digest)
                    REFERENCES {trf_gauge_samples}(space_id, series_ref, sample_key, event_at, id, digest),
                FOREIGN KEY (space_id, input_partition, source_seq, id)
                    REFERENCES {trf_source_inputs}(space_id, input_partition, source_seq, gauge_sample_id)
                    DEFERRABLE INITIALLY DEFERRED,
                CHECK ((revision = 1 AND state = 'active' AND num_nonnulls(predecessor_id, predecessor_digest) = 0)
                    OR (revision > 1 AND num_nonnulls(predecessor_id, predecessor_digest) = 2)),
                CHECK ((state = 'active' AND byte_level IS NOT NULL AND byte_level >= 0)
                    OR (state = 'retracted' AND byte_level IS NULL))
            )
            SQL,
            <<<'SQL'
            CREATE UNIQUE INDEX {trf_gauge_predecessor} ON {trf_gauge_samples}(space_id, predecessor_id)
                WHERE predecessor_id IS NOT NULL
            SQL,
            <<<'SQL'
            CREATE INDEX {trf_gauge_event_order} ON {trf_gauge_samples}(space_id, series_ref, event_at, source_seq)
            SQL,
            <<<'SQL'
            ALTER TABLE {trf_source_inputs} ADD CONSTRAINT {trf_input_gauge_sample}
                FOREIGN KEY (space_id, input_partition, source_seq, gauge_sample_id)
                    REFERENCES {trf_gauge_samples}(space_id, input_partition, source_seq, id)
                    DEFERRABLE INITIALLY DEFERRED
            SQL,
            <<<'SQL'
            CREATE TRIGGER {trf_gauge_samples_immutable} BEFORE UPDATE OR DELETE OR TRUNCATE ON {trf_gauge_samples}
                FOR EACH STATEMENT EXECUTE FUNCTION {trf_usage_append_only}()
            SQL,
            <<<'SQL'
            CREATE TABLE {trf_window_series} (
                space_id uuid NOT NULL,
                window_id uuid NOT NULL,
                series_ref text NOT NULL CHECK (series_ref <> ''),
                meter_id uuid NOT NULL,
                source_ref jsonb NOT NULL,
                basis_ref text NOT NULL CHECK (basis_ref <> ''),
                metric text NOT NULL CHECK (metric IN ('time_weighted_avg', 'peak', 'latest')),
                dirty boolean NOT NULL DEFAULT true,
                revision_digest text CHECK (revision_digest ~ '^[0-9a-f]{64}$'),
                pending_input_windows jsonb NOT NULL DEFAULT '[]' CHECK (jsonb_typeof(pending_input_windows) = 'array'),
                PRIMARY KEY (space_id, window_id, series_ref),
                FOREIGN KEY (space_id, window_id) REFERENCES {trf_stream_windows}(space_id, id),
                FOREIGN KEY (space_id, meter_id) REFERENCES {trf_meters}(space_id, id)
            )
            SQL,
            <<<'SQL'
            CREATE INDEX {trf_window_series_lookup} ON {trf_window_series}(space_id, series_ref, window_id);
            SQL);
    }

    public function down(): void
    {
        if (! $this->shouldRun()) {
            throw new LogicException('Tariffler rollback must use the central database connection.');
        }

        $this->sql(<<<'SQL'
            ALTER TABLE {trf_source_inputs} DROP CONSTRAINT {trf_input_gauge_sample}
            SQL,
            <<<'SQL'
            DROP TABLE {trf_gauge_samples}, {trf_window_series}
            SQL,
            <<<'SQL'
            ALTER TABLE {trf_source_inputs} DROP CONSTRAINT {trf_input_gauge_position}, DROP CONSTRAINT {trf_input_gauge_outcome}
            SQL,
            <<<'SQL'
            ALTER TABLE {trf_movements} DROP CONSTRAINT {trf_movement_seat}, DROP CONSTRAINT {trf_movement_seat_pool}
            SQL,
            <<<'SQL'
            DROP TABLE {trf_seat_allocations}
            SQL,
            <<<'SQL'
            ALTER TABLE {trf_stream_windows} DROP COLUMN series_revision_digest;
            SQL);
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
            ) ?? throw new LogicException('Could not wrap meter SQL identifiers.'));
        }
    }
};
