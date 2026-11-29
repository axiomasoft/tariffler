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
                ADD COLUMN sealed_out_through numeric(38,0) CHECK (sealed_out_through >= 0),
                ADD COLUMN input_watermark_at timestamptz CHECK (input_watermark_at >= ends_at)
            SQL,
            <<<'SQL'
            CREATE TABLE {trf_window_sources} (
                space_id uuid NOT NULL,
                window_id uuid NOT NULL,
                input_partition text NOT NULL CHECK (input_partition <> ''),
                source_ref jsonb NOT NULL,
                PRIMARY KEY (space_id, input_partition),
                UNIQUE (space_id, window_id, input_partition, source_ref),
                FOREIGN KEY (space_id, window_id) REFERENCES {trf_stream_windows}(space_id, id)
            )
            SQL,
            <<<'SQL'
            CREATE TABLE {trf_source_inputs} (
                space_id uuid NOT NULL,
                window_id uuid NOT NULL,
                input_partition text NOT NULL CHECK (input_partition <> ''),
                source_ref jsonb NOT NULL,
                source_seq numeric(38,0) NOT NULL CHECK (source_seq > 0),
                input_digest text NOT NULL CHECK (input_digest ~ '^[0-9a-f]{64}$'),
                fact_revision_id uuid,
                gauge_sample_id uuid,
                outcome text NOT NULL CHECK (outcome <> ''),
                PRIMARY KEY (space_id, input_partition, source_seq),
                FOREIGN KEY (space_id, window_id) REFERENCES {trf_stream_windows}(space_id, id),
                FOREIGN KEY (space_id, window_id, input_partition, source_ref)
                    REFERENCES {trf_window_sources}(space_id, window_id, input_partition, source_ref),
                FOREIGN KEY (space_id, fact_revision_id) REFERENCES {trf_usage_revisions}(space_id, id),
                CHECK (num_nonnulls(fact_revision_id, gauge_sample_id) <= 1)
            )
            SQL,
            'CREATE INDEX {trf_source_inputs_window} ON {trf_source_inputs} (space_id, window_id, input_partition, source_seq)',
            <<<'SQL'
            CREATE UNIQUE INDEX {trf_source_inputs_fact} ON {trf_source_inputs} (space_id, window_id, fact_revision_id)
                WHERE fact_revision_id IS NOT NULL
            SQL,
            <<<'SQL'
            CREATE TABLE {trf_source_attestations} (
                space_id uuid NOT NULL,
                window_id uuid NOT NULL,
                input_partition text NOT NULL CHECK (input_partition <> ''),
                source_ref jsonb NOT NULL,
                generation integer NOT NULL CHECK (generation > 0),
                first_seq numeric(38,0),
                last_seq numeric(38,0),
                count numeric(38,0) NOT NULL,
                digest text NOT NULL CHECK (digest ~ '^[0-9a-f]{64}$'),
                watermark timestamptz NOT NULL,
                repair_ref jsonb,
                PRIMARY KEY (space_id, window_id, input_partition, generation),
                FOREIGN KEY (space_id, window_id) REFERENCES {trf_stream_windows}(space_id, id),
                FOREIGN KEY (space_id, window_id, input_partition, source_ref)
                    REFERENCES {trf_window_sources}(space_id, window_id, input_partition, source_ref),
                CHECK ((count = 0 AND first_seq IS NULL AND last_seq IS NULL)
                    OR (count > 0 AND first_seq IS NOT NULL AND last_seq IS NOT NULL
                        AND first_seq > 0 AND count = last_seq - first_seq + 1))
            )
            SQL,
            <<<'SQL'
            CREATE TABLE {trf_outbox_sequences} (
                space_id uuid NOT NULL,
                window_id uuid NOT NULL,
                out_through numeric(38,0) NOT NULL DEFAULT 0 CHECK (out_through >= 0),
                PRIMARY KEY (space_id, window_id),
                FOREIGN KEY (space_id, window_id) REFERENCES {trf_stream_windows}(space_id, id)
            )
            SQL,
            <<<'SQL'
            CREATE TABLE {trf_outbox} (
                space_id uuid NOT NULL,
                id uuid NOT NULL,
                window_id uuid NOT NULL,
                out_seq numeric(38,0) NOT NULL CHECK (out_seq > 0),
                line_key text NOT NULL,
                source_ref jsonb NOT NULL,
                fact_id text NOT NULL CHECK (fact_id = line_key),
                export_revision numeric(38,0) NOT NULL CHECK (export_revision > 0),
                usage_revision_id uuid NOT NULL,
                mapping_ref text NOT NULL,
                quantity numeric(38,0) NOT NULL CHECK (quantity >= 0),
                payload jsonb NOT NULL CHECK (jsonb_typeof(payload) = 'object'),
                digest text NOT NULL CHECK (digest ~ '^[0-9a-f]{64}$'),
                PRIMARY KEY (space_id, id),
                UNIQUE (space_id, window_id, out_seq),
                UNIQUE (space_id, source_ref, fact_id, export_revision),
                FOREIGN KEY (space_id, window_id) REFERENCES {trf_stream_windows}(space_id, id),
                FOREIGN KEY (space_id, usage_revision_id) REFERENCES {trf_usage_revisions}(space_id, id)
            )
            SQL,
            'CREATE INDEX {trf_outbox_window_lines} ON {trf_outbox} (space_id, window_id, line_key, export_revision DESC)',
            <<<'SQL'
            CREATE TABLE {trf_window_manifests} (
                space_id uuid NOT NULL,
                window_id uuid NOT NULL,
                generation integer NOT NULL CHECK (generation > 0),
                prior_digest text CHECK (prior_digest ~ '^[0-9a-f]{64}$'),
                zero_billable boolean NOT NULL,
                bills_count numeric(38,0) NOT NULL CHECK (bills_count >= 0 AND bills_count <= out_through),
                out_through numeric(38,0) NOT NULL,
                effective_revisions_digest text NOT NULL CHECK (effective_revisions_digest ~ '^[0-9a-f]{64}$'),
                digest text NOT NULL CHECK (digest ~ '^[0-9a-f]{64}$'),
                payload jsonb NOT NULL CHECK (jsonb_typeof(payload) = 'object'),
                PRIMARY KEY (space_id, window_id, generation),
                FOREIGN KEY (space_id, window_id) REFERENCES {trf_stream_windows}(space_id, id),
                CHECK ((generation = 1) = (prior_digest IS NULL)),
                CHECK (zero_billable = (out_through = 0))
            )
            SQL);

        foreach (['window_sources', 'source_inputs', 'outbox', 'window_manifests'] as $table) {
            $this->sql("CREATE TRIGGER {trf_{$table}_immutable} BEFORE UPDATE OR DELETE OR TRUNCATE ON {trf_{$table}}
                FOR EACH STATEMENT EXECUTE FUNCTION {trf_usage_append_only}()");
        }

        $this->sql(<<<'SQL'
            CREATE FUNCTION {trf_guard_source_attestation_update}() RETURNS trigger LANGUAGE plpgsql AS $$
            DECLARE published_generation integer;
            BEGIN
                SELECT CASE WHEN sealed_out_through IS NOT NULL THEN generation ELSE 0 END INTO STRICT published_generation
                    FROM {trf_stream_windows} WHERE space_id = OLD.space_id AND id = OLD.window_id FOR NO KEY UPDATE;
                IF OLD.generation <> published_generation + 1
                    OR ROW(OLD.space_id, OLD.window_id, OLD.input_partition, OLD.generation, OLD.source_ref)
                        IS DISTINCT FROM ROW(NEW.space_id, NEW.window_id, NEW.input_partition, NEW.generation, NEW.source_ref)
                    OR NEW.last_seq IS NULL OR NEW.watermark < OLD.watermark
                    OR (OLD.last_seq IS NOT NULL AND (NEW.first_seq IS DISTINCT FROM OLD.first_seq OR NEW.last_seq <= OLD.last_seq)) THEN
                    RAISE EXCEPTION 'Only a pending source attestation can extend its range' USING ERRCODE = '55000';
                END IF;
                RETURN NEW;
            END;
            $$
            SQL,
            'CREATE TRIGGER {trf_source_attestations_extend} BEFORE UPDATE ON {trf_source_attestations}
                FOR EACH ROW EXECUTE FUNCTION {trf_guard_source_attestation_update}()',
            'CREATE TRIGGER {trf_source_attestations_immutable} BEFORE DELETE OR TRUNCATE ON {trf_source_attestations}
                FOR EACH STATEMENT EXECUTE FUNCTION {trf_usage_append_only}()');
    }

    public function down(): void
    {
        if (! $this->shouldRun()) {
            throw new LogicException('Tariffler rollback must use the central database connection.');
        }

        $this->sql(<<<'SQL'
            DROP TABLE {trf_window_manifests}, {trf_outbox}, {trf_outbox_sequences}, {trf_source_attestations}, {trf_source_inputs},
                {trf_window_sources}
            SQL,
            'DROP FUNCTION {trf_guard_source_attestation_update}()',
            'ALTER TABLE {trf_stream_windows} DROP COLUMN sealed_out_through, DROP COLUMN input_watermark_at');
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
            ) ?? throw new LogicException('Could not wrap delivery SQL identifiers.'));
        }
    }
};
