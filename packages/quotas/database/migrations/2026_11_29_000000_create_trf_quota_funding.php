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
        $active = DB::getDefaultConnection();

        return $active === $central || $active === $central.'::direct';
    }

    public function up(): void
    {
        if (! $this->shouldRun()) {
            return;
        }

        $this->sql($this->database(), <<<'SQL'
            CREATE TABLE {trf_meters} (
                space_id uuid NOT NULL REFERENCES {trf_spaces}(id),
                id uuid NOT NULL,
                meter_key text NOT NULL,
                version text NOT NULL,
                unit text NOT NULL,
                scale integer NOT NULL CHECK (scale BETWEEN 0 AND 38),
                aggregation text NOT NULL CHECK (aggregation IN ('additive', 'seat_occupancy', 'storage_gauge')),
                dimension_schema jsonb NOT NULL,
                handler_id text NOT NULL,
                handler_version text NOT NULL,
                digest text NOT NULL,
                PRIMARY KEY (space_id, id),
                UNIQUE (space_id, meter_key, version),
                UNIQUE (space_id, id, unit)
            );
            SQL,
            <<<'SQL'
            CREATE TABLE {trf_pools} (
                space_id uuid NOT NULL REFERENCES {trf_spaces}(id),
                id uuid NOT NULL,
                pool_key text NOT NULL,
                owner_ref jsonb NOT NULL,
                meter_id uuid NOT NULL,
                mode text NOT NULL CHECK (mode IN ('finite_grants', 'unlimited', 'seats')),
                calendar_ref jsonb NOT NULL,
                calendar_version text NOT NULL,
                calendar_rules jsonb NOT NULL,
                PRIMARY KEY (space_id, id),
                UNIQUE (space_id, pool_key),
                UNIQUE (space_id, id, meter_id),
                UNIQUE (space_id, id, meter_id, mode),
                FOREIGN KEY (space_id, meter_id) REFERENCES {trf_meters}(space_id, id)
            );
            SQL,
            <<<'SQL'
            CREATE TABLE {trf_pool_bindings} (
                space_id uuid NOT NULL REFERENCES {trf_spaces}(id),
                id uuid NOT NULL,
                binding_key text NOT NULL,
                revision integer NOT NULL CHECK (revision > 0),
                segment integer NOT NULL CHECK (segment > 0),
                assignment_id uuid NOT NULL,
                included_basis_ref text NOT NULL,
                coverage_selector text NOT NULL CHECK (coverage_selector <> ''),
                scope_ref text NOT NULL,
                meter_id uuid NOT NULL,
                pool_id uuid NOT NULL,
                sublimit_key text,
                sublimit_minor numeric(38,0) CHECK (sublimit_minor >= 0),
                sublimit_calendar_ref jsonb,
                sublimit_calendar_version text,
                sublimit_calendar_rules jsonb,
                valid tstzrange NOT NULL CHECK (NOT isempty(valid) AND lower_inc(valid) AND NOT upper_inc(valid)),
                known int8range NOT NULL CHECK (NOT isempty(known) AND lower_inc(known) AND NOT upper_inc(known)),
                recorded_at timestamptz NOT NULL,
                PRIMARY KEY (space_id, id),
                UNIQUE (space_id, binding_key, revision, segment),
                FOREIGN KEY (space_id, assignment_id) REFERENCES {trf_assignments}(space_id, id),
                FOREIGN KEY (space_id, pool_id, meter_id) REFERENCES {trf_pools}(space_id, id, meter_id),
                CHECK (num_nonnulls(sublimit_key, sublimit_minor, sublimit_calendar_ref,
                    sublimit_calendar_version, sublimit_calendar_rules) IN (0, 5)),
                EXCLUDE USING gist (space_id WITH =, assignment_id WITH =, included_basis_ref WITH =,
                    coverage_selector WITH =, scope_ref WITH =, meter_id WITH =, valid WITH &&, known WITH &&)
            );
            SQL,
            <<<'SQL'
            CREATE TABLE {trf_consents} (
                space_id uuid NOT NULL REFERENCES {trf_spaces}(id),
                id uuid NOT NULL,
                consent_key text NOT NULL,
                revision integer NOT NULL CHECK (revision > 0),
                segment integer NOT NULL CHECK (segment > 0),
                bucket_key text NOT NULL,
                overage_basis_ref text NOT NULL,
                payer_ref text NOT NULL,
                signer_ref jsonb NOT NULL,
                agreement_ref jsonb NOT NULL,
                agreement_revision text NOT NULL,
                component_ref jsonb NOT NULL,
                meter_id uuid NOT NULL,
                unit text NOT NULL,
                cap_minor numeric(38,0) NOT NULL CHECK (cap_minor >= 0),
                calendar_ref jsonb NOT NULL,
                calendar_version text NOT NULL,
                calendar_rules jsonb NOT NULL,
                mode text NOT NULL,
                evidence_ref jsonb NOT NULL,
                evidence_digest text NOT NULL,
                valid tstzrange NOT NULL CHECK (NOT isempty(valid) AND lower_inc(valid) AND NOT upper_inc(valid)),
                known int8range NOT NULL CHECK (NOT isempty(known) AND lower_inc(known) AND NOT upper_inc(known)),
                recorded_at timestamptz NOT NULL,
                PRIMARY KEY (space_id, id),
                UNIQUE (space_id, consent_key, revision, segment),
                FOREIGN KEY (space_id, meter_id, unit) REFERENCES {trf_meters}(space_id, id, unit),
                EXCLUDE USING gist (space_id WITH =, consent_key WITH =, valid WITH &&, known WITH &&)
            );
            SQL,
            <<<'SQL'
            CREATE INDEX {trf_consents_basis} ON {trf_consents}
                USING gist (space_id, overage_basis_ref, meter_id, valid, known);
            SQL,
            <<<'SQL'
            CREATE TABLE {trf_pool_balances} (
                space_id uuid NOT NULL REFERENCES {trf_spaces}(id),
                pool_id uuid NOT NULL,
                meter_id uuid NOT NULL,
                mode text NOT NULL,
                granted numeric(38,0),
                held numeric(38,0) NOT NULL DEFAULT 0 CHECK (held >= 0),
                used numeric(38,0) NOT NULL DEFAULT 0 CHECK (used >= 0),
                expired numeric(38,0) NOT NULL DEFAULT 0 CHECK (expired >= 0),
                PRIMARY KEY (space_id, pool_id),
                FOREIGN KEY (space_id, pool_id, meter_id, mode) REFERENCES {trf_pools}(space_id, id, meter_id, mode),
                CHECK (
                    (mode = 'unlimited' AND granted IS NULL AND expired = 0)
                    OR (mode = 'finite_grants' AND granted IS NOT NULL AND granted >= held + used + expired)
                    OR (mode = 'seats' AND granted IS NOT NULL AND expired = 0 AND granted >= held + used)
                )
            );
            SQL,
            <<<'SQL'
            CREATE TABLE {trf_grants} (
                space_id uuid NOT NULL REFERENCES {trf_spaces}(id),
                id uuid NOT NULL,
                pool_id uuid NOT NULL,
                occurrence_key text NOT NULL,
                schedule_ref jsonb,
                replaced_grant_id uuid,
                amendment_ref text,
                beneficiary_ref jsonb NOT NULL,
                agreement_revision text NOT NULL,
                initial_minor numeric(38,0) NOT NULL CHECK (initial_minor >= 0),
                granted numeric(38,0) NOT NULL CHECK (granted >= 0),
                held numeric(38,0) NOT NULL DEFAULT 0 CHECK (held >= 0),
                used numeric(38,0) NOT NULL DEFAULT 0 CHECK (used >= 0),
                expired numeric(38,0) NOT NULL DEFAULT 0 CHECK (expired >= 0),
                priority integer NOT NULL,
                starts_at timestamptz NOT NULL,
                expires_at timestamptz,
                voided_at timestamptz,
                void_reason text,
                void_evidence_ref jsonb,
                void_source_ref jsonb,
                created_at timestamptz NOT NULL,
                funding_evidence jsonb NOT NULL,
                PRIMARY KEY (space_id, id),
                UNIQUE (space_id, occurrence_key),
                UNIQUE (space_id, pool_id, id),
                FOREIGN KEY (space_id, pool_id) REFERENCES {trf_pool_balances}(space_id, pool_id),
                FOREIGN KEY (space_id, pool_id, replaced_grant_id) REFERENCES {trf_grants}(space_id, pool_id, id),
                CHECK ((replaced_grant_id IS NULL) = (amendment_ref IS NULL)),
                CHECK (expires_at IS NULL OR starts_at < expires_at),
                CHECK (granted >= held + used + expired)
            );
            SQL,
            <<<'SQL'
            CREATE UNIQUE INDEX {trf_grants_amendment} ON {trf_grants} (space_id, replaced_grant_id, amendment_ref)
                WHERE replaced_grant_id IS NOT NULL;
            SQL,
            <<<'SQL'
            CREATE INDEX {trf_grants_queue} ON {trf_grants} (space_id, pool_id, priority, expires_at, created_at, id);
            SQL,
            <<<'SQL'
            CREATE TABLE {trf_binding_windows} (
                space_id uuid NOT NULL REFERENCES {trf_spaces}(id),
                id uuid NOT NULL,
                pool_id uuid NOT NULL,
                sublimit_key text NOT NULL,
                period_key text NOT NULL,
                starts_at timestamptz NOT NULL,
                ends_at timestamptz NOT NULL,
                calendar_version text NOT NULL,
                limit_minor numeric(38,0) NOT NULL CHECK (limit_minor >= 0),
                held numeric(38,0) NOT NULL DEFAULT 0 CHECK (held >= 0),
                used numeric(38,0) NOT NULL DEFAULT 0 CHECK (used >= 0),
                PRIMARY KEY (space_id, id),
                UNIQUE (space_id, pool_id, id),
                UNIQUE (space_id, pool_id, sublimit_key, period_key),
                FOREIGN KEY (space_id, pool_id) REFERENCES {trf_pool_balances}(space_id, pool_id),
                CHECK (starts_at < ends_at AND held + used <= limit_minor),
                EXCLUDE USING gist (space_id WITH =, pool_id WITH =, sublimit_key WITH =,
                    tstzrange(starts_at, ends_at, '[)') WITH &&)
            );
            SQL,
            <<<'SQL'
            CREATE TABLE {trf_consent_windows} (
                space_id uuid NOT NULL REFERENCES {trf_spaces}(id),
                id uuid NOT NULL,
                bucket_key text NOT NULL,
                payer_ref text NOT NULL,
                meter_id uuid NOT NULL,
                period_key text NOT NULL,
                starts_at timestamptz NOT NULL,
                ends_at timestamptz NOT NULL,
                calendar_version text NOT NULL,
                cap_minor numeric(38,0) NOT NULL CHECK (cap_minor >= 0),
                held numeric(38,0) NOT NULL DEFAULT 0 CHECK (held >= 0),
                used numeric(38,0) NOT NULL DEFAULT 0 CHECK (used >= 0),
                PRIMARY KEY (space_id, id),
                UNIQUE (space_id, bucket_key, payer_ref, meter_id, period_key),
                FOREIGN KEY (space_id, meter_id) REFERENCES {trf_meters}(space_id, id),
                CHECK (starts_at < ends_at AND held + used <= cap_minor),
                EXCLUDE USING gist (space_id WITH =, bucket_key WITH =, payer_ref WITH =, meter_id WITH =,
                    tstzrange(starts_at, ends_at, '[)') WITH &&)
            );
            SQL,
            <<<'SQL'
            CREATE TABLE {trf_movements} (
                space_id uuid NOT NULL REFERENCES {trf_spaces}(id),
                effect_key text NOT NULL,
                kind text NOT NULL,
                source_ref jsonb NOT NULL,
                reservation_part_id uuid,
                usage_revision_id uuid,
                transfer_ref text,
                pool_id uuid,
                grant_id uuid,
                binding_window_id uuid,
                consent_window_id uuid,
                seat_id uuid,
                delta_granted numeric(38,0) NOT NULL DEFAULT 0,
                delta_held numeric(38,0) NOT NULL DEFAULT 0,
                delta_used numeric(38,0) NOT NULL DEFAULT 0,
                delta_expired numeric(38,0) NOT NULL DEFAULT 0,
                cap_held_delta numeric(38,0) NOT NULL DEFAULT 0,
                cap_used_delta numeric(38,0) NOT NULL DEFAULT 0,
                limit_held_delta numeric(38,0) NOT NULL DEFAULT 0,
                limit_used_delta numeric(38,0) NOT NULL DEFAULT 0,
                effective_at timestamptz NOT NULL DEFAULT clock_timestamp(),
                posted_at timestamptz NOT NULL DEFAULT clock_timestamp(),
                PRIMARY KEY (space_id, effect_key),
                FOREIGN KEY (space_id, pool_id) REFERENCES {trf_pool_balances}(space_id, pool_id),
                FOREIGN KEY (space_id, pool_id, grant_id) REFERENCES {trf_grants}(space_id, pool_id, id),
                FOREIGN KEY (space_id, binding_window_id) REFERENCES {trf_binding_windows}(space_id, id),
                FOREIGN KEY (space_id, pool_id, binding_window_id) REFERENCES {trf_binding_windows}(space_id, pool_id, id),
                FOREIGN KEY (space_id, consent_window_id) REFERENCES {trf_consent_windows}(space_id, id),
                CHECK (num_nonnulls(pool_id, binding_window_id, consent_window_id) > 0),
                CHECK (grant_id IS NULL OR pool_id IS NOT NULL),
                CHECK ((transfer_ref IS NOT NULL) = (kind IN ('transfer_out', 'transfer_in'))),
                CHECK (transfer_ref IS NULL OR (grant_id IS NOT NULL AND delta_held = 0 AND delta_used = 0
                    AND delta_expired = 0 AND cap_held_delta = 0 AND cap_used_delta = 0
                    AND limit_held_delta = 0 AND limit_used_delta = 0 AND (
                        (kind = 'transfer_out' AND delta_granted < 0) OR (kind = 'transfer_in' AND delta_granted > 0)
                    )))
            );
            SQL,
            <<<'SQL'
            CREATE UNIQUE INDEX {trf_movements_transfer_side} ON {trf_movements} (space_id, transfer_ref, kind)
                WHERE transfer_ref IS NOT NULL;
            SQL,
            <<<'SQL'
            CREATE INDEX {trf_movements_pool} ON {trf_movements} (space_id, pool_id, grant_id, posted_at);
            SQL,
            <<<'SQL'
            CREATE INDEX {trf_movements_consent} ON {trf_movements} (space_id, consent_window_id, posted_at);
            SQL,
            <<<'SQL'
            CREATE FUNCTION {trf_movements_append_only}() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                RAISE EXCEPTION 'Tariffler movements are append-only' USING ERRCODE = '55000';
            END
            $$;
            SQL,
            <<<'SQL'
            CREATE TRIGGER {trf_movements_immutable} BEFORE UPDATE OR DELETE OR TRUNCATE ON {trf_movements}
                FOR EACH STATEMENT EXECUTE FUNCTION {trf_movements_append_only}();
            SQL,
            <<<'SQL'
            CREATE FUNCTION {trf_movements_check_transfer}() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                IF NOT EXISTS (
                    SELECT 1 FROM {trf_movements} AS movement
                    JOIN {trf_pool_balances} AS balance
                      ON balance.space_id = movement.space_id AND balance.pool_id = movement.pool_id
                    WHERE movement.space_id = NEW.space_id AND movement.transfer_ref = NEW.transfer_ref
                    HAVING count(*) = 2 AND count(DISTINCT movement.pool_id) = 2
                       AND count(DISTINCT balance.meter_id) = 1 AND sum(movement.delta_granted) = 0
                ) THEN
                    RAISE EXCEPTION 'Tariffler transfer requires a balanced pair across pools of one meter'
                        USING ERRCODE = '23514';
                END IF;
                RETURN NULL;
            END
            $$;
            SQL,
            <<<'SQL'
            CREATE CONSTRAINT TRIGGER {trf_movements_balanced} AFTER INSERT ON {trf_movements}
                DEFERRABLE INITIALLY DEFERRED FOR EACH ROW WHEN (NEW.transfer_ref IS NOT NULL)
                EXECUTE FUNCTION {trf_movements_check_transfer}();
            SQL);
    }

    public function down(): void
    {
        if (! $this->shouldRun()) {
            throw new LogicException('Tariffler rollback must use the central database connection.');
        }

        $this->sql($this->database(), <<<'SQL'
            DROP TABLE {trf_movements}, {trf_consent_windows}, {trf_binding_windows}, {trf_grants},
                {trf_pool_balances}, {trf_consents}, {trf_pool_bindings}, {trf_pools}, {trf_meters};
            SQL,
            <<<'SQL'
            DROP FUNCTION {trf_movements_check_transfer}(), {trf_movements_append_only}();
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
