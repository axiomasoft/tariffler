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

        $this->sql(
            <<<'SQL'
            CREATE TABLE {trf_delivery_receipts} (
                space_id uuid NOT NULL,
                window_id uuid NOT NULL,
                scope_digest text NOT NULL CHECK (scope_digest ~ '^[0-9a-f]{64}$'),
                recipient_ref text NOT NULL CHECK (recipient_ref <> ''),
                outbox_id uuid NOT NULL,
                out_seq numeric(38,0) NOT NULL CHECK (out_seq > 0),
                line_key text NOT NULL CHECK (line_key <> ''),
                export_revision numeric(38,0) NOT NULL CHECK (export_revision > 0),
                committed_digest text NOT NULL CHECK (committed_digest ~ '^[0-9a-f]{64}$'),
                receipt_ref text CHECK (receipt_ref <> ''),
                conflicted boolean NOT NULL DEFAULT false,
                conflict_reason text CHECK (conflict_reason <> ''),
                conflict_digest text CHECK (conflict_digest ~ '^[0-9a-f]{64}$'),
                conflict_receipt_ref text CHECK (conflict_receipt_ref <> ''),
                recorded_at timestamptz NOT NULL DEFAULT clock_timestamp(),
                conflicted_at timestamptz,
                PRIMARY KEY (space_id, scope_digest, outbox_id),
                UNIQUE (space_id, scope_digest, window_id, out_seq),
                FOREIGN KEY (space_id, window_id) REFERENCES {trf_stream_windows}(space_id, id),
                FOREIGN KEY (space_id, outbox_id) REFERENCES {trf_outbox}(space_id, id),
                CHECK (
                    (conflicted = false AND receipt_ref IS NOT NULL AND conflict_reason IS NULL
                        AND conflict_digest IS NULL AND conflict_receipt_ref IS NULL AND conflicted_at IS NULL)
                    OR (conflicted = true AND conflict_reason IS NOT NULL AND conflicted_at IS NOT NULL)
                )
            )
            SQL,
            'CREATE INDEX {trf_delivery_receipts_window} ON {trf_delivery_receipts} (space_id, window_id, scope_digest, out_seq)',
            <<<'SQL'
            CREATE FUNCTION {trf_guard_delivery_receipt_update}() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                IF OLD.conflicted = true
                    OR NEW.conflicted = false
                    OR ROW(OLD.space_id, OLD.window_id, OLD.scope_digest, OLD.recipient_ref, OLD.outbox_id, OLD.out_seq,
                        OLD.line_key, OLD.export_revision, OLD.committed_digest, OLD.recorded_at)
                        IS DISTINCT FROM ROW(NEW.space_id, NEW.window_id, NEW.scope_digest, NEW.recipient_ref, NEW.outbox_id, NEW.out_seq,
                        NEW.line_key, NEW.export_revision, NEW.committed_digest, NEW.recorded_at)
                    OR (OLD.receipt_ref IS NOT NULL AND OLD.receipt_ref IS DISTINCT FROM NEW.receipt_ref) THEN
                    RAISE EXCEPTION 'Delivery receipts are immutable once recorded; only a first conflict mark is allowed' USING ERRCODE = '55000';
                END IF;
                RETURN NEW;
            END;
            $$
            SQL,
            'CREATE TRIGGER {trf_delivery_receipts_guard} BEFORE UPDATE ON {trf_delivery_receipts}
                FOR EACH ROW EXECUTE FUNCTION {trf_guard_delivery_receipt_update}()',
            'CREATE TRIGGER {trf_delivery_receipts_immutable} BEFORE DELETE OR TRUNCATE ON {trf_delivery_receipts}
                FOR EACH STATEMENT EXECUTE FUNCTION {trf_usage_append_only}()',
        );
    }

    public function down(): void
    {
        if (! $this->shouldRun()) {
            throw new LogicException('Tariffler rollback must use the central database connection.');
        }

        $this->sql(
            'DROP TABLE {trf_delivery_receipts}',
            'DROP FUNCTION {trf_guard_delivery_receipt_update}()',
        );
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
            ) ?? throw new LogicException('Could not wrap delivery receipt SQL identifiers.'));
        }
    }
};
