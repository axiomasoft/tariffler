<?php

declare(strict_types=1);

use Illuminate\Database\Connection;
use Illuminate\Database\Migrations\Migration;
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

        $database = DB::connection();
        if ($database->getDriverName() !== 'pgsql') {
            throw new LogicException('Tariffler migrations require PostgreSQL.');
        }

        $this->runSql($database, <<<'SQL'
            CREATE FUNCTION {trf_ref_key}(ref_value jsonb) RETURNS text
                LANGUAGE sql IMMUTABLE STRICT
                RETURN CASE WHEN jsonb_typeof(ref_value -> 'namespace') = 'string' AND ref_value ->> 'namespace' <> ''
                    AND jsonb_typeof(ref_value -> 'type') = 'string' AND ref_value ->> 'type' <> ''
                    AND jsonb_typeof(ref_value -> 'external_id') = 'string' AND ref_value ->> 'external_id' <> ''
                    THEN jsonb_object(
                        ARRAY['namespace', 'type', 'external_id'],
                        ARRAY[ref_value ->> 'namespace', ref_value ->> 'type', ref_value ->> 'external_id']
                    )::text
                END;
            SQL,
            <<<'SQL'
            CREATE TABLE {trf_commands} (
                space_id uuid NOT NULL REFERENCES {trf_spaces} (id) ON DELETE RESTRICT,
                source_ref jsonb NOT NULL,
                source_key text GENERATED ALWAYS AS ({trf_ref_key}(source_ref)) STORED,
                command_kind text NOT NULL,
                operation_key text NOT NULL,
                input_digest text NOT NULL,
                digest_version integer NOT NULL DEFAULT 1,
                result_code text NOT NULL CHECK (result_code IN ('succeeded', 'rejected', 'idempotency_conflict', 'busy')),
                result_ref text,
                result_body jsonb NOT NULL DEFAULT '{}',
                recorded_at timestamptz NOT NULL,
                policy_epoch bigint CHECK (policy_epoch > 0),
                PRIMARY KEY (space_id, source_key, command_kind, operation_key)
            );
            SQL,
            <<<'SQL'
            CREATE UNIQUE INDEX {trf_commands_policy_epoch}
                ON {trf_commands} (space_id, policy_epoch) WHERE policy_epoch IS NOT NULL;
            SQL,
            <<<'SQL'
            CREATE INDEX {trf_commands_policy_time}
                ON {trf_commands} (space_id, recorded_at, policy_epoch) WHERE policy_epoch IS NOT NULL;
            SQL,
            <<<'SQL'
            CREATE TABLE {trf_authority_heads} (
                space_id uuid NOT NULL REFERENCES {trf_spaces} (id) ON DELETE RESTRICT,
                authority_ref jsonb NOT NULL,
                stream_scope_ref jsonb NOT NULL,
                authority_key text GENERATED ALWAYS AS ({trf_ref_key}(authority_ref)) STORED,
                stream_scope_key text GENERATED ALWAYS AS ({trf_ref_key}(stream_scope_ref)) STORED,
                head_kind text NOT NULL CHECK (head_kind IN ('stream', 'subject')),
                scope_key text NOT NULL,
                epoch bigint NOT NULL CHECK (epoch >= 0),
                observed_through bigint NOT NULL CHECK (observed_through >= 0),
                stream_gap boolean NOT NULL,
                blocked boolean NOT NULL,
                proof_policy_version text NOT NULL,
                PRIMARY KEY (space_id, authority_key, stream_scope_key, head_kind, scope_key)
            );
            SQL,
            <<<'SQL'
            CREATE TABLE {trf_plans} (
                space_id uuid NOT NULL REFERENCES {trf_spaces} (id) ON DELETE RESTRICT,
                id uuid NOT NULL,
                plan_key text NOT NULL,
                family_key text NOT NULL,
                title text NOT NULL,
                retired_at timestamptz,
                PRIMARY KEY (space_id, id),
                UNIQUE (space_id, plan_key)
            );
            SQL,
            <<<'SQL'
            CREATE INDEX {trf_plans_family} ON {trf_plans} (space_id, family_key, plan_key);
            SQL,
            <<<'SQL'
            CREATE TABLE {trf_features} (
                space_id uuid NOT NULL REFERENCES {trf_spaces} (id) ON DELETE RESTRICT,
                id uuid NOT NULL,
                feature_key text NOT NULL,
                definition_version integer NOT NULL CHECK (definition_version > 0),
                kind text NOT NULL CHECK (kind IN ('boolean', 'metered')),
                requires_context boolean NOT NULL,
                handler_id text NOT NULL,
                handler_version text NOT NULL,
                config_schema_ref jsonb NOT NULL,
                config_schema_version text NOT NULL,
                PRIMARY KEY (space_id, id),
                UNIQUE (space_id, feature_key, definition_version),
                UNIQUE (space_id, id, feature_key)
            );
            SQL,
            <<<'SQL'
            CREATE TABLE {trf_plan_versions} (
                space_id uuid NOT NULL REFERENCES {trf_spaces} (id) ON DELETE RESTRICT,
                id uuid NOT NULL,
                plan_id uuid NOT NULL,
                version integer NOT NULL CHECK (version > 0),
                state text NOT NULL DEFAULT 'draft' CHECK (state IN ('draft', 'published', 'retired')),
                draft_revision integer NOT NULL DEFAULT 1 CHECK (draft_revision > 0),
                draft_token uuid NOT NULL,
                base_version_id uuid,
                terms_digest text,
                published_at timestamptz,
                published_by jsonb,
                retired_at timestamptz,
                PRIMARY KEY (space_id, id),
                UNIQUE (space_id, plan_id, version),
                FOREIGN KEY (space_id, plan_id) REFERENCES {trf_plans} (space_id, id) ON DELETE RESTRICT,
                FOREIGN KEY (space_id, base_version_id) REFERENCES {trf_plan_versions} (space_id, id) ON DELETE RESTRICT,
                CHECK (base_version_id IS DISTINCT FROM id),
                CHECK (
                    (state = 'draft' AND terms_digest IS NULL AND published_at IS NULL AND published_by IS NULL AND retired_at IS NULL)
                    OR (state IN ('published', 'retired') AND terms_digest ~ '^[0-9a-f]{64}$' AND terms_digest IS NOT NULL
                        AND published_at IS NOT NULL AND published_by IS NOT NULL
                        AND ((state = 'published' AND retired_at IS NULL) OR (state = 'retired' AND retired_at >= published_at AND retired_at IS NOT NULL)))
                )
            );
            SQL,
            <<<'SQL'
            CREATE TABLE {trf_plan_terms} (
                space_id uuid NOT NULL REFERENCES {trf_spaces} (id) ON DELETE RESTRICT,
                id uuid NOT NULL,
                version_id uuid NOT NULL,
                feature_id uuid NOT NULL,
                feature_key text NOT NULL,
                rule_state text NOT NULL CHECK (rule_state IN ('denied', 'enabled', 'limited', 'unlimited')),
                limit_minor numeric(38, 0),
                meter_policy_ref jsonb,
                params_json jsonb CHECK (jsonb_typeof(params_json) = 'object'),
                schema_version text,
                override_policy text NOT NULL CHECK (override_policy IN ('forbidden', 'narrow_only', 'allowed')),
                origin_version_id uuid NOT NULL,
                PRIMARY KEY (space_id, id),
                UNIQUE (space_id, version_id, feature_key),
                FOREIGN KEY (space_id, feature_id, feature_key) REFERENCES {trf_features} (space_id, id, feature_key) ON DELETE RESTRICT,
                FOREIGN KEY (space_id, version_id) REFERENCES {trf_plan_versions} (space_id, id) ON DELETE RESTRICT,
                FOREIGN KEY (space_id, origin_version_id) REFERENCES {trf_plan_versions} (space_id, id) ON DELETE RESTRICT,
                CHECK (
                    (rule_state = 'limited' AND limit_minor IS NOT NULL AND limit_minor >= 0 AND limit_minor < 'Infinity'::numeric)
                    OR (rule_state IN ('denied', 'enabled', 'unlimited') AND limit_minor IS NULL)
                )
            );
            SQL,
            <<<'SQL'
            CREATE INDEX {trf_plan_terms_feature} ON {trf_plan_terms} (space_id, feature_id, version_id);
            SQL,
            <<<'SQL'
            CREATE TABLE {trf_assignments} (
                space_id uuid NOT NULL REFERENCES {trf_spaces} (id) ON DELETE RESTRICT,
                id uuid NOT NULL,
                assignment_key text NOT NULL,
                PRIMARY KEY (space_id, id),
                UNIQUE (space_id, assignment_key)
            );
            SQL,
            <<<'SQL'
            CREATE TABLE {trf_assignment_revisions} (
                space_id uuid NOT NULL REFERENCES {trf_spaces} (id) ON DELETE RESTRICT,
                id uuid NOT NULL,
                assignment_id uuid NOT NULL,
                revision integer NOT NULL CHECK (revision > 0),
                segment integer NOT NULL CHECK (segment > 0),
                subject_ref jsonb NOT NULL,
                subject_key text GENERATED ALWAYS AS ({trf_ref_key}(subject_ref)) STORED NOT NULL,
                service_context text,
                context_key text GENERATED ALWAYS AS (coalesce(service_context, '')) STORED NOT NULL,
                slot text NOT NULL,
                plan_version_id uuid NOT NULL,
                agreement_ref jsonb,
                agreement_revision text,
                component_ref jsonb,
                priority integer NOT NULL DEFAULT 0,
                funding_mode text NOT NULL CHECK (funding_mode IN ('none', 'direct', 'self_pay')),
                included_basis_ref jsonb,
                overage_basis_ref jsonb,
                payer_ref jsonb,
                valid tstzrange NOT NULL,
                known int8range NOT NULL,
                closed_by_revision integer CHECK (closed_by_revision > revision),
                recorded_at timestamptz NOT NULL,
                evidence_ref jsonb NOT NULL,
                PRIMARY KEY (space_id, id),
                UNIQUE (space_id, assignment_id, revision, segment),
                FOREIGN KEY (space_id, assignment_id) REFERENCES {trf_assignments} (space_id, id) ON DELETE RESTRICT,
                FOREIGN KEY (space_id, plan_version_id) REFERENCES {trf_plan_versions} (space_id, id) ON DELETE RESTRICT,
                CHECK (service_context <> ''),
                CHECK (NOT isempty(valid) AND lower_inc(valid) AND isfinite(lower(valid))
                    AND NOT upper_inc(valid) AND (upper_inf(valid) OR isfinite(upper(valid)))),
                CHECK (NOT isempty(known) AND lower(known) IS NOT NULL AND lower(known) > 0),
                CHECK (funding_mode <> 'none' OR (agreement_ref IS NULL AND agreement_revision IS NULL
                    AND component_ref IS NULL AND included_basis_ref IS NULL AND overage_basis_ref IS NULL AND payer_ref IS NULL)),
                CHECK ((overage_basis_ref IS NULL AND payer_ref IS NULL)
                    OR ({trf_ref_key}(overage_basis_ref) IS NOT NULL AND {trf_ref_key}(payer_ref) IS NOT NULL)),
                EXCLUDE USING gist (space_id WITH =, subject_key WITH =, context_key WITH =, slot WITH =, valid WITH &&, known WITH &&)
            );
            SQL,
            <<<'SQL'
            CREATE TABLE {trf_overrides} (
                space_id uuid NOT NULL REFERENCES {trf_spaces} (id) ON DELETE RESTRICT,
                id uuid NOT NULL,
                override_key text NOT NULL,
                revision integer NOT NULL CHECK (revision > 0),
                segment integer NOT NULL CHECK (segment > 0),
                target_ref jsonb NOT NULL,
                target_key text GENERATED ALWAYS AS ({trf_ref_key}(target_ref)) STORED NOT NULL,
                service_context text,
                context_key text GENERATED ALWAYS AS (coalesce(service_context, '')) STORED NOT NULL,
                feature_id uuid NOT NULL,
                slot text GENERATED ALWAYS AS (CASE WHEN action = 'local_block' THEN action ELSE action || ':' || assignment_id::text END) STORED NOT NULL,
                priority integer NOT NULL DEFAULT 0,
                assignment_id uuid,
                action text NOT NULL CHECK (action IN ('local_block', 'narrow_limit', 'replace_rule')),
                value jsonb,
                authority_ref jsonb NOT NULL,
                evidence_ref jsonb NOT NULL,
                valid tstzrange NOT NULL,
                known int8range NOT NULL,
                closed_by_revision integer CHECK (closed_by_revision > revision),
                recorded_at timestamptz NOT NULL,
                PRIMARY KEY (space_id, id),
                UNIQUE (space_id, override_key, revision, segment),
                FOREIGN KEY (space_id, assignment_id) REFERENCES {trf_assignments} (space_id, id) ON DELETE RESTRICT,
                FOREIGN KEY (space_id, feature_id) REFERENCES {trf_features} (space_id, id) ON DELETE RESTRICT,
                CHECK (service_context <> ''),
                CHECK (NOT isempty(valid) AND lower_inc(valid) AND isfinite(lower(valid))
                    AND NOT upper_inc(valid) AND (upper_inf(valid) OR isfinite(upper(valid)))),
                CHECK (NOT isempty(known) AND lower(known) IS NOT NULL AND lower(known) > 0),
                CHECK ((action = 'local_block' AND value IS NULL)
                    OR (action <> 'local_block' AND assignment_id IS NOT NULL AND value IS NOT NULL)),
                EXCLUDE USING gist (space_id WITH =, target_key WITH =, context_key WITH =, feature_id WITH =,
                    slot WITH =, priority WITH =, valid WITH &&, known WITH &&)
            );
            SQL);

        $this->runSql($database, <<<'SQL'
            CREATE FUNCTION {trf_guard_plan_version}() RETURNS trigger LANGUAGE plpgsql AS $$
            DECLARE
                base_state text;
            BEGIN
                IF TG_OP = 'DELETE' THEN
                    IF OLD.state = 'draft' THEN
                        RETURN OLD;
                    END IF;
                    RAISE EXCEPTION 'Published plan versions are immutable' USING ERRCODE = '55000';
                END IF;

                IF TG_OP = 'UPDATE' AND OLD.state <> 'draft' THEN
                    IF OLD.state = 'published' AND NEW.state = 'retired' AND NEW.retired_at IS NOT NULL
                        AND (to_jsonb(NEW) - 'state' - 'retired_at') = (to_jsonb(OLD) - 'state' - 'retired_at') THEN
                        RETURN NEW;
                    END IF;
                    RAISE EXCEPTION 'Published plan versions are immutable' USING ERRCODE = '55000';
                END IF;

                IF (TG_OP = 'INSERT' AND NEW.state <> 'draft') OR NEW.state = 'retired' THEN
                    RAISE EXCEPTION 'Invalid plan version transition' USING ERRCODE = '55000';
                END IF;

                IF NEW.base_version_id IS NOT NULL AND (
                    TG_OP = 'INSERT' OR (NEW.space_id, NEW.base_version_id, NEW.state)
                        IS DISTINCT FROM (OLD.space_id, OLD.base_version_id, OLD.state)
                ) THEN
                    EXECUTE format('SELECT state FROM %I.%I WHERE space_id = $1 AND id = $2 FOR SHARE', TG_TABLE_SCHEMA, TG_TABLE_NAME)
                        INTO base_state USING NEW.space_id, NEW.base_version_id;
                    IF base_state IS DISTINCT FROM 'published' THEN
                        RAISE EXCEPTION 'Base version must be published in the same space' USING ERRCODE = '23503';
                    END IF;
                END IF;

                IF TG_OP = 'INSERT' THEN
                    NEW.draft_token := gen_random_uuid();
                ELSE
                    IF NEW.draft_token IS DISTINCT FROM OLD.draft_token THEN
                        RAISE EXCEPTION 'Draft token is immutable' USING ERRCODE = '55000';
                    END IF;
                    IF (NEW.space_id, NEW.id, NEW.plan_id, NEW.version, NEW.base_version_id)
                        IS DISTINCT FROM (OLD.space_id, OLD.id, OLD.plan_id, OLD.version, OLD.base_version_id) THEN
                        NEW.draft_revision := greatest(NEW.draft_revision, OLD.draft_revision + 1);
                    ELSIF NEW.draft_revision < OLD.draft_revision THEN
                        RAISE EXCEPTION 'Draft revision cannot decrease' USING ERRCODE = '55000';
                    END IF;
                END IF;
                RETURN NEW;
            END
            $$;
            SQL,
            <<<'SQL'
            CREATE TRIGGER trf_guard_plan_version BEFORE INSERT OR UPDATE OR DELETE ON {trf_plan_versions}
                FOR EACH ROW EXECUTE FUNCTION {trf_guard_plan_version}();
            SQL,
            <<<'SQL'
            CREATE FUNCTION {trf_guard_plan_term}() RETURNS trigger LANGUAGE plpgsql AS $$
            DECLARE
                parent_state text;
                advance_revision text := format(
                    'UPDATE %I.%I SET draft_revision = draft_revision + 1 WHERE space_id = $1 AND id = $2',
                    TG_TABLE_SCHEMA, TG_ARGV[0]
                );
            BEGIN
                IF TG_OP <> 'INSERT' THEN
                    EXECUTE format('SELECT state FROM %I.%I WHERE space_id = $1 AND id = $2 FOR NO KEY UPDATE', TG_TABLE_SCHEMA, TG_ARGV[0])
                        INTO parent_state USING OLD.space_id, OLD.version_id;
                    IF parent_state IS DISTINCT FROM 'draft' THEN
                        RAISE EXCEPTION 'Published plan terms are immutable' USING ERRCODE = '55000';
                    END IF;
                    EXECUTE advance_revision USING OLD.space_id, OLD.version_id;
                END IF;

                IF TG_OP = 'DELETE' THEN
                    RETURN OLD;
                END IF;

                IF TG_OP = 'INSERT' OR (NEW.space_id, NEW.version_id) IS DISTINCT FROM (OLD.space_id, OLD.version_id) THEN
                    EXECUTE format('SELECT state FROM %I.%I WHERE space_id = $1 AND id = $2 FOR NO KEY UPDATE', TG_TABLE_SCHEMA, TG_ARGV[0])
                        INTO parent_state USING NEW.space_id, NEW.version_id;
                    IF parent_state IS NULL THEN
                        RAISE EXCEPTION 'Term parent version must exist in the same space' USING ERRCODE = '23503';
                    END IF;
                    IF parent_state <> 'draft' THEN
                        RAISE EXCEPTION 'Published plan terms are immutable' USING ERRCODE = '55000';
                    END IF;
                    EXECUTE advance_revision USING NEW.space_id, NEW.version_id;
                END IF;
                IF TG_OP = 'INSERT' OR (NEW.space_id, NEW.feature_id) IS DISTINCT FROM (OLD.space_id, OLD.feature_id) THEN
                    -- Create a new row version so an editor with an older snapshot cannot miss this reference.
                    EXECUTE format('UPDATE %I.%I SET handler_version = handler_version WHERE space_id = $1 AND id = $2', TG_TABLE_SCHEMA, TG_ARGV[1])
                        USING NEW.space_id, NEW.feature_id;
                END IF;
                RETURN NEW;
            END
            $$;
            SQL,
            <<<'SQL'
            CREATE TRIGGER trf_guard_plan_term BEFORE INSERT OR UPDATE OR DELETE ON {trf_plan_terms}
                FOR EACH ROW EXECUTE FUNCTION {trf_guard_plan_term}({trf_plan_versions}, {trf_features});
            SQL,
            <<<'SQL'
            CREATE FUNCTION {trf_guard_plan_truncate}() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                RAISE EXCEPTION 'Catalog history cannot be truncated' USING ERRCODE = '55000';
            END
            $$;
            SQL,
            <<<'SQL'
            CREATE TRIGGER trf_guard_plan_truncate BEFORE TRUNCATE ON {trf_plan_terms}
                FOR EACH STATEMENT EXECUTE FUNCTION {trf_guard_plan_truncate}();
            SQL,
            <<<'SQL'
            CREATE FUNCTION {trf_guard_feature_definition}() RETURNS trigger LANGUAGE plpgsql AS $$
            DECLARE
                referenced boolean;
            BEGIN
                EXECUTE format('SELECT EXISTS (SELECT 1 FROM %1$I.%2$I WHERE space_id = $1 AND feature_id = $2)
                    OR EXISTS (SELECT 1 FROM %1$I.%3$I WHERE space_id = $1 AND feature_id = $2)', TG_TABLE_SCHEMA, TG_ARGV[0], TG_ARGV[1])
                    INTO referenced USING OLD.space_id, OLD.id;
                IF referenced THEN
                    RAISE EXCEPTION 'Referenced feature definitions are immutable' USING ERRCODE = '55000';
                END IF;
                RETURN NEW;
            END
            $$;
            SQL,
            <<<'SQL'
            CREATE TRIGGER trf_guard_feature_definition BEFORE UPDATE ON {trf_features}
                FOR EACH ROW WHEN (OLD.* IS DISTINCT FROM NEW.*)
                EXECUTE FUNCTION {trf_guard_feature_definition}({trf_plan_terms}, {trf_overrides});
            SQL,
            <<<'SQL'
            CREATE FUNCTION {trf_lock_override_feature}() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                -- Serialize new override references with feature definition edits as for plan terms.
                EXECUTE format('UPDATE %I.%I SET handler_version = handler_version WHERE space_id = $1 AND id = $2', TG_TABLE_SCHEMA, TG_ARGV[0])
                    USING NEW.space_id, NEW.feature_id;
                RETURN NEW;
            END
            $$;
            SQL,
            <<<'SQL'
            CREATE TRIGGER trf_lock_override_feature BEFORE INSERT OR UPDATE OF space_id, feature_id ON {trf_overrides}
                FOR EACH ROW EXECUTE FUNCTION {trf_lock_override_feature}({trf_features});
            SQL);
    }

    public function down(): void
    {
        if (! $this->shouldRun()) {
            $connection = CentralConnection::name();

            throw new LogicException("Tariffler rollback must use the [{$connection}] database connection.");
        }

        $this->runSql(DB::connection(), <<<'SQL'
            DROP TABLE {trf_overrides}, {trf_assignment_revisions}, {trf_assignments}, {trf_plan_terms},
                {trf_plan_versions}, {trf_features}, {trf_plans}, {trf_authority_heads}, {trf_commands};
            SQL,
            <<<'SQL'
            DROP FUNCTION {trf_lock_override_feature}(), {trf_guard_feature_definition}(), {trf_guard_plan_truncate}(),
                {trf_guard_plan_term}(), {trf_guard_plan_version}(), {trf_ref_key}(jsonb);
            SQL);
    }

    private function runSql(Connection $database, string ...$statements): void
    {
        $grammar = $database->getQueryGrammar();
        foreach ($statements as $statement) {
            $sql = preg_replace_callback(
                '/\{(trf_[a-z_]+)\}/',
                static fn (array $matches): string => $grammar->wrapTable($matches[1]),
                $statement,
            ) ?? throw new LogicException('Could not wrap catalog SQL identifiers.');
            $database->statement($sql);
        }
    }
};
