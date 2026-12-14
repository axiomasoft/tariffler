CREATE TABLE trf_meters (
  space_id uuid NOT NULL REFERENCES trf_spaces(id), id uuid NOT NULL, meter_key text NOT NULL, version text NOT NULL, unit text NOT NULL, scale integer NOT NULL CHECK (scale BETWEEN 0 AND 38), aggregation text NOT NULL CHECK (aggregation IN ('additive', 'seat_occupancy', 'storage_gauge')), dimension_schema jsonb NOT NULL, handler_id text NOT NULL, handler_version text NOT NULL, digest text NOT NULL,
  PRIMARY KEY (space_id, id), UNIQUE (space_id, meter_key, version), UNIQUE (space_id, id, unit)
);
CREATE TABLE trf_pools (
  space_id uuid NOT NULL REFERENCES trf_spaces(id), id uuid NOT NULL, pool_key text NOT NULL, owner_ref jsonb NOT NULL, meter_id uuid NOT NULL, mode text NOT NULL CONSTRAINT trf_pools_mode_check CHECK (mode IN ('finite_grants', 'unlimited', 'seats', 'capacity')), calendar_ref jsonb NOT NULL, calendar_version text NOT NULL, calendar_rules jsonb NOT NULL,
  PRIMARY KEY (space_id, id), UNIQUE (space_id, pool_key), UNIQUE (space_id, id, meter_id), UNIQUE (space_id, id, meter_id, mode), FOREIGN KEY (space_id, meter_id) REFERENCES trf_meters(space_id, id)
);
CREATE TABLE trf_pool_bindings (
  space_id uuid NOT NULL REFERENCES trf_spaces(id), id uuid NOT NULL, binding_key text NOT NULL, revision integer NOT NULL CHECK (revision > 0), segment integer NOT NULL CHECK (segment > 0), assignment_id uuid NOT NULL, included_basis_ref text NOT NULL, coverage_selector text NOT NULL CHECK (coverage_selector <> ''), scope_ref text NOT NULL, meter_id uuid NOT NULL, pool_id uuid NOT NULL, sublimit_key text, sublimit_minor numeric(38,0) CHECK (sublimit_minor >= 0), sublimit_calendar_ref jsonb, sublimit_calendar_version text, sublimit_calendar_rules jsonb, valid tstzrange NOT NULL CHECK (NOT isempty(valid) AND lower_inc(valid) AND NOT upper_inc(valid)), known int8range NOT NULL CHECK (NOT isempty(known) AND lower_inc(known) AND NOT upper_inc(known)), recorded_at timestamptz NOT NULL, scope_mode varchar(24) NOT NULL DEFAULT 'exact_leaf' CHECK (scope_mode IN ('exact_leaf', 'ancestor_hop')),
  PRIMARY KEY (space_id, id), UNIQUE (space_id, binding_key, revision, segment), CONSTRAINT trf_binding_meter_unique UNIQUE (space_id, id, meter_id), FOREIGN KEY (space_id, assignment_id) REFERENCES trf_assignments(space_id, id), FOREIGN KEY (space_id, pool_id, meter_id) REFERENCES trf_pools(space_id, id, meter_id),
  CHECK (num_nonnulls(sublimit_key, sublimit_minor, sublimit_calendar_ref, sublimit_calendar_version, sublimit_calendar_rules) IN (0, 5)),
  EXCLUDE USING gist (space_id WITH =, assignment_id WITH =, included_basis_ref WITH =, coverage_selector WITH =, scope_ref WITH =, meter_id WITH =, valid WITH &&, known WITH &&),
  CONSTRAINT trf_ancestor_sublimit_unique EXCLUDE USING gist (space_id WITH =, pool_id WITH =, scope_ref WITH =, sublimit_key WITH =, valid WITH &&, known WITH &&) WHERE (scope_mode = 'ancestor_hop')
);
CREATE TABLE trf_pool_binding_pools (
  space_id uuid NOT NULL, binding_id uuid NOT NULL, pool_id uuid NOT NULL, meter_id uuid NOT NULL, rank integer NOT NULL, role varchar(24) NOT NULL, sublimit_key text, created_at timestamptz NOT NULL DEFAULT now(),
  PRIMARY KEY (space_id, binding_id, rank), UNIQUE (space_id, binding_id, pool_id), CONSTRAINT trf_chain_binding_fk FOREIGN KEY (space_id, binding_id, meter_id) REFERENCES trf_pool_bindings(space_id, id, meter_id) ON DELETE RESTRICT, FOREIGN KEY (space_id, pool_id, meter_id) REFERENCES trf_pools(space_id, id, meter_id),
  CHECK (rank >= 1 AND role IN ('primary_included', 'secondary_topup') AND ((role = 'primary_included') = (rank = 1)))
);
CREATE UNIQUE INDEX trf_pool_binding_pools_single_primary_idx ON trf_pool_binding_pools (space_id, binding_id) WHERE role = 'primary_included';
CREATE FUNCTION trf_chain_fill_meter() RETURNS trigger LANGUAGE plpgsql AS $$ BEGIN SELECT meter_id INTO NEW.meter_id FROM trf_pool_bindings WHERE space_id = NEW.space_id AND id = NEW.binding_id; RETURN NEW; END $$;
CREATE TRIGGER trf_chain_fill_meter_tg BEFORE INSERT ON trf_pool_binding_pools FOR EACH ROW WHEN (NEW.meter_id IS NULL) EXECUTE FUNCTION trf_chain_fill_meter();
CREATE FUNCTION trf_require_primary(s uuid, b uuid) RETURNS void LANGUAGE plpgsql AS $$ BEGIN IF EXISTS (SELECT 1 FROM trf_pool_bindings WHERE space_id = s AND id = b AND upper_inf(known)) AND NOT EXISTS (SELECT 1 FROM trf_pool_binding_pools WHERE space_id = s AND binding_id = b AND rank = 1) THEN RAISE EXCEPTION 'A binding requires a primary included pool' USING ERRCODE = '23514'; END IF; END $$;
CREATE FUNCTION trf_check_binding_primary() RETURNS trigger LANGUAGE plpgsql AS $$ BEGIN IF TG_OP <> 'DELETE' THEN PERFORM trf_require_primary(NEW.space_id, NEW.id); END IF; RETURN NULL; END $$;
CREATE FUNCTION trf_check_chain_primary() RETURNS trigger LANGUAGE plpgsql AS $$ BEGIN IF TG_OP <> 'INSERT' THEN PERFORM trf_require_primary(OLD.space_id, OLD.binding_id); END IF; IF TG_OP <> 'DELETE' THEN PERFORM trf_require_primary(NEW.space_id, NEW.binding_id); END IF; RETURN NULL; END $$;
CREATE CONSTRAINT TRIGGER trf_pool_binding_require_primary_tg AFTER INSERT OR UPDATE OR DELETE ON trf_pool_bindings DEFERRABLE INITIALLY DEFERRED FOR EACH ROW EXECUTE FUNCTION trf_check_binding_primary();
CREATE CONSTRAINT TRIGGER trf_pool_binding_pools_require_primary_tg AFTER INSERT OR UPDATE OR DELETE ON trf_pool_binding_pools DEFERRABLE INITIALLY DEFERRED FOR EACH ROW EXECUTE FUNCTION trf_check_chain_primary();
CREATE FUNCTION trf_keep_scope_mode() RETURNS trigger LANGUAGE plpgsql AS $$ BEGIN IF OLD.scope_mode <> NEW.scope_mode THEN RAISE EXCEPTION 'Binding scope mode is immutable' USING ERRCODE = '23514'; END IF; RETURN NEW; END $$;
CREATE TRIGGER trf_binding_scope_mode_tg BEFORE UPDATE OF scope_mode ON trf_pool_bindings FOR EACH ROW EXECUTE FUNCTION trf_keep_scope_mode();
CREATE TABLE trf_consents (
  space_id uuid NOT NULL REFERENCES trf_spaces(id), id uuid NOT NULL, consent_key text NOT NULL, revision integer NOT NULL CHECK (revision > 0), segment integer NOT NULL CHECK (segment > 0), bucket_key text NOT NULL, overage_basis_ref text NOT NULL, payer_ref text NOT NULL, signer_ref jsonb NOT NULL, agreement_ref jsonb NOT NULL, agreement_revision text NOT NULL, component_ref jsonb NOT NULL, meter_id uuid NOT NULL, unit text NOT NULL, cap_minor numeric(38,0) NOT NULL CHECK (cap_minor >= 0), calendar_ref jsonb NOT NULL, calendar_version text NOT NULL, calendar_rules jsonb NOT NULL, mode text NOT NULL, evidence_ref jsonb NOT NULL, evidence_digest text NOT NULL, valid tstzrange NOT NULL CHECK (NOT isempty(valid) AND lower_inc(valid) AND NOT upper_inc(valid)), known int8range NOT NULL CHECK (NOT isempty(known) AND lower_inc(known) AND NOT upper_inc(known)), recorded_at timestamptz NOT NULL, price_ref jsonb, billing_route_version text,
  PRIMARY KEY (space_id, id), UNIQUE (space_id, consent_key, revision, segment), FOREIGN KEY (space_id, meter_id, unit) REFERENCES trf_meters(space_id, id, unit), CHECK ((price_ref IS NULL) = (billing_route_version IS NULL)),
  EXCLUDE USING gist (space_id WITH =, consent_key WITH =, valid WITH &&, known WITH &&)
);
CREATE INDEX trf_consents_basis ON trf_consents USING gist (space_id, overage_basis_ref, meter_id, valid, known);
CREATE TABLE trf_pool_balances (
  space_id uuid NOT NULL REFERENCES trf_spaces(id), pool_id uuid NOT NULL, meter_id uuid NOT NULL, mode text NOT NULL, granted numeric(38,0), held numeric(38,0) NOT NULL DEFAULT 0 CHECK (held >= 0), used numeric(38,0) NOT NULL DEFAULT 0 CHECK (used >= 0), expired numeric(38,0) NOT NULL DEFAULT 0 CHECK (expired >= 0), frozen numeric(38,0) NOT NULL DEFAULT 0 CHECK (frozen >= 0),
  PRIMARY KEY (space_id, pool_id), FOREIGN KEY (space_id, pool_id, meter_id, mode) REFERENCES trf_pools(space_id, id, meter_id, mode),
  CONSTRAINT trf_pool_balances_mode_check CHECK ((mode = 'unlimited' AND granted IS NULL AND expired = 0 AND frozen = 0) OR (mode = 'finite_grants' AND granted IS NOT NULL AND granted >= held + used + expired + frozen) OR (mode IN ('seats', 'capacity') AND granted IS NOT NULL AND expired = 0 AND frozen = 0 AND granted >= held + used))
);
CREATE TABLE trf_grants (
  space_id uuid NOT NULL REFERENCES trf_spaces(id), id uuid NOT NULL, pool_id uuid NOT NULL, occurrence_key text NOT NULL, schedule_ref jsonb, replaced_grant_id uuid, amendment_ref text, beneficiary_ref jsonb NOT NULL, agreement_revision text NOT NULL, initial_minor numeric(38,0) NOT NULL CHECK (initial_minor >= 0), granted numeric(38,0) NOT NULL CHECK (granted >= 0), held numeric(38,0) NOT NULL DEFAULT 0 CHECK (held >= 0), used numeric(38,0) NOT NULL DEFAULT 0 CHECK (used >= 0), expired numeric(38,0) NOT NULL DEFAULT 0 CHECK (expired >= 0), priority integer NOT NULL, starts_at timestamptz NOT NULL, expires_at timestamptz, voided_at timestamptz, void_reason text, void_evidence_ref jsonb, void_source_ref jsonb, created_at timestamptz NOT NULL, funding_evidence jsonb NOT NULL, frozen numeric(38,0) NOT NULL DEFAULT 0 CHECK (frozen >= 0),
  PRIMARY KEY (space_id, id), UNIQUE (space_id, occurrence_key), UNIQUE (space_id, pool_id, id), FOREIGN KEY (space_id, pool_id) REFERENCES trf_pool_balances(space_id, pool_id), FOREIGN KEY (space_id, pool_id, replaced_grant_id) REFERENCES trf_grants(space_id, pool_id, id),
  CHECK ((replaced_grant_id IS NULL) = (amendment_ref IS NULL)), CHECK (expires_at IS NULL OR starts_at < expires_at), CONSTRAINT trf_grants_balance_check CHECK (granted >= held + used + expired + frozen)
);
CREATE UNIQUE INDEX trf_grants_amendment ON trf_grants (space_id, replaced_grant_id, amendment_ref) WHERE replaced_grant_id IS NOT NULL;
CREATE INDEX trf_grants_queue ON trf_grants (space_id, pool_id, priority, expires_at, created_at, id);
CREATE TABLE trf_grant_freezes (
  space_id uuid NOT NULL REFERENCES trf_spaces(id), id uuid NOT NULL, pool_id uuid NOT NULL, grant_id uuid NOT NULL, effective_grant_id uuid NOT NULL, operation_key text NOT NULL CHECK (operation_key <> ''), amount_minor numeric(38,0) NOT NULL CHECK (amount_minor > 0), state text NOT NULL CHECK (state IN ('frozen', 'committed', 'released')), reissued_grant_id uuid, reason text NOT NULL CHECK (reason <> ''), evidence_ref jsonb NOT NULL, source_ref jsonb NOT NULL, source_key text GENERATED ALWAYS AS (trf_ref_key(source_ref)) STORED NOT NULL, created_at timestamptz NOT NULL, resolved_at timestamptz,
  PRIMARY KEY (space_id, id), UNIQUE (space_id, source_key, operation_key), FOREIGN KEY (space_id, pool_id, grant_id) REFERENCES trf_grants(space_id, pool_id, id), FOREIGN KEY (space_id, pool_id, effective_grant_id) REFERENCES trf_grants(space_id, pool_id, id), FOREIGN KEY (space_id, pool_id, reissued_grant_id) REFERENCES trf_grants(space_id, pool_id, id),
  CHECK ((state = 'frozen' AND resolved_at IS NULL AND reissued_grant_id IS NULL) OR (state IN ('committed', 'released') AND resolved_at IS NOT NULL))
);
CREATE INDEX trf_grant_freezes_grant ON trf_grant_freezes (space_id, effective_grant_id, state, id);
CREATE TABLE trf_binding_windows (
  space_id uuid NOT NULL REFERENCES trf_spaces(id), id uuid NOT NULL, pool_id uuid NOT NULL, sublimit_key text NOT NULL, period_key text NOT NULL, starts_at timestamptz NOT NULL, ends_at timestamptz NOT NULL, calendar_version text NOT NULL, limit_minor numeric(38,0) NOT NULL CHECK (limit_minor >= 0), held numeric(38,0) NOT NULL DEFAULT 0 CHECK (held >= 0), used numeric(38,0) NOT NULL DEFAULT 0 CHECK (used >= 0), ancestor boolean NOT NULL DEFAULT false,
  PRIMARY KEY (space_id, id), UNIQUE (space_id, pool_id, id), UNIQUE (space_id, pool_id, sublimit_key, period_key), FOREIGN KEY (space_id, pool_id) REFERENCES trf_pool_balances(space_id, pool_id), CHECK (starts_at < ends_at AND held + used <= limit_minor),
  EXCLUDE USING gist (space_id WITH =, pool_id WITH =, sublimit_key WITH =, tstzrange(starts_at, ends_at, '[)') WITH &&)
);
CREATE TABLE trf_consent_windows (
  space_id uuid NOT NULL REFERENCES trf_spaces(id), id uuid NOT NULL, bucket_key text NOT NULL, payer_ref text NOT NULL, meter_id uuid NOT NULL, period_key text NOT NULL, starts_at timestamptz NOT NULL, ends_at timestamptz NOT NULL, calendar_version text NOT NULL, cap_minor numeric(38,0) NOT NULL CHECK (cap_minor >= 0), held numeric(38,0) NOT NULL DEFAULT 0 CHECK (held >= 0), used numeric(38,0) NOT NULL DEFAULT 0 CHECK (used >= 0),
  PRIMARY KEY (space_id, id), UNIQUE (space_id, bucket_key, payer_ref, meter_id, period_key), FOREIGN KEY (space_id, meter_id) REFERENCES trf_meters(space_id, id), CHECK (starts_at < ends_at AND held + used <= cap_minor),
  EXCLUDE USING gist (space_id WITH =, bucket_key WITH =, payer_ref WITH =, meter_id WITH =, tstzrange(starts_at, ends_at, '[)') WITH &&)
);
CREATE TABLE trf_decision_snapshots (
  space_id uuid NOT NULL REFERENCES trf_spaces(id), id uuid NOT NULL, format_version integer NOT NULL CHECK (format_version > 0), effective_at timestamptz NOT NULL, known_seq bigint NOT NULL CHECK (known_seq >= 0), original_basis_ref text NOT NULL, period_ref text NOT NULL, body jsonb NOT NULL, digest text NOT NULL CHECK (digest ~ '^[0-9a-f]{64}$'), PRIMARY KEY (space_id, id)
);
CREATE INDEX trf_snapshots_basis_period ON trf_decision_snapshots (space_id, original_basis_ref, period_ref);
CREATE TABLE trf_reservations (
  space_id uuid NOT NULL REFERENCES trf_spaces(id), id uuid NOT NULL, source_ref jsonb NOT NULL, operation_key text NOT NULL, work_ref text NOT NULL, snapshot_id uuid NOT NULL, state text NOT NULL CHECK (state IN ('held', 'dispatching', 'pending_reconciliation', 'settled', 'released', 'expired')), dispatch_attempt text, lease_until timestamptz NOT NULL, fence bigint NOT NULL CHECK (fence > 0), state_version bigint NOT NULL CHECK (state_version > 0),
  PRIMARY KEY (space_id, id), UNIQUE (space_id, source_ref, operation_key), FOREIGN KEY (space_id, snapshot_id) REFERENCES trf_decision_snapshots(space_id, id),
  CHECK (state NOT IN ('dispatching', 'pending_reconciliation', 'settled') OR dispatch_attempt IS NOT NULL), CHECK (state NOT IN ('held', 'expired') OR dispatch_attempt IS NULL)
);
CREATE INDEX trf_reservations_lease ON trf_reservations (lease_until, id) WHERE state IN ('held', 'dispatching');
CREATE INDEX trf_reservations_pending ON trf_reservations (space_id, source_ref, state, id) WHERE state = 'pending_reconciliation';
CREATE TABLE trf_reservation_parts (
  space_id uuid NOT NULL, id uuid NOT NULL, reservation_id uuid NOT NULL, ordinal integer NOT NULL CHECK (ordinal > 0), meter_id uuid NOT NULL, pool_id uuid, grant_id uuid, binding_window_id uuid, consent_window_id uuid, included_max numeric(38,0) NOT NULL CHECK (included_max >= 0), billable_max numeric(38,0) NOT NULL CHECK (billable_max >= 0), rank integer CHECK (rank >= 1), role varchar(24) CHECK (role IN ('primary_included', 'secondary_topup', 'overage_consent')), grant_expires_at timestamptz, grant_version text, ancestor_binding_window_ids jsonb NOT NULL DEFAULT '[]' CHECK (jsonb_typeof(ancestor_binding_window_ids) = 'array'),
  PRIMARY KEY (space_id, id), UNIQUE (space_id, reservation_id, ordinal), FOREIGN KEY (space_id, reservation_id) REFERENCES trf_reservations(space_id, id), FOREIGN KEY (space_id, meter_id) REFERENCES trf_meters(space_id, id), FOREIGN KEY (space_id, pool_id, meter_id) REFERENCES trf_pools(space_id, id, meter_id), FOREIGN KEY (space_id, pool_id, grant_id) REFERENCES trf_grants(space_id, pool_id, id), FOREIGN KEY (space_id, binding_window_id) REFERENCES trf_binding_windows(space_id, id), FOREIGN KEY (space_id, pool_id, binding_window_id) REFERENCES trf_binding_windows(space_id, pool_id, id), FOREIGN KEY (space_id, consent_window_id) REFERENCES trf_consent_windows(space_id, id),
  CHECK ((included_max > 0 AND billable_max = 0 AND pool_id IS NOT NULL AND consent_window_id IS NULL) OR (included_max = 0 AND billable_max > 0 AND consent_window_id IS NOT NULL AND num_nonnulls(pool_id, grant_id, binding_window_id) = 0))
);
CREATE TABLE trf_usage_revisions (
  space_id uuid NOT NULL, id uuid NOT NULL, source_ref jsonb NOT NULL, fact_id text NOT NULL CHECK (fact_id <> ''), revision bigint NOT NULL CHECK (revision > 0), predecessor_id uuid, predecessor_digest text, reservation_id uuid, snapshot_id uuid NOT NULL, work_ref text, attempt_ref text, meter_id uuid NOT NULL, unit text NOT NULL CHECK (unit <> ''), quantity numeric(38,0) NOT NULL CHECK (quantity >= 0), physical_breakdown jsonb NOT NULL, started_at timestamptz NOT NULL, ended_at timestamptz NOT NULL CHECK (ended_at > started_at), evidence_ref jsonb NOT NULL, reason_ref jsonb, digest text NOT NULL CHECK (digest ~ '^[0-9a-f]{64}$'), result_body jsonb NOT NULL, recorded_at timestamptz NOT NULL DEFAULT clock_timestamp(),
  PRIMARY KEY (space_id, id), UNIQUE (space_id, source_ref, fact_id, revision), UNIQUE (space_id, id, source_ref, fact_id), FOREIGN KEY (space_id, predecessor_id, source_ref, fact_id) REFERENCES trf_usage_revisions(space_id, id, source_ref, fact_id), FOREIGN KEY (space_id, reservation_id) REFERENCES trf_reservations(space_id, id), FOREIGN KEY (space_id, snapshot_id) REFERENCES trf_decision_snapshots(space_id, id), FOREIGN KEY (space_id, meter_id) REFERENCES trf_meters(space_id, id),
  CHECK ((revision = 1 AND num_nonnulls(predecessor_id, predecessor_digest, reason_ref) = 0) OR (revision > 1 AND num_nonnulls(predecessor_id, predecessor_digest, reason_ref) = 3)), CHECK (reservation_id IS NULL OR (work_ref IS NOT NULL AND attempt_ref IS NOT NULL))
);
CREATE UNIQUE INDEX trf_usage_predecessor ON trf_usage_revisions (space_id, predecessor_id) WHERE predecessor_id IS NOT NULL;
CREATE UNIQUE INDEX trf_usage_initial_reservation ON trf_usage_revisions (space_id, reservation_id) WHERE revision = 1 AND reservation_id IS NOT NULL;
CREATE TABLE trf_usage_allocations (
  space_id uuid NOT NULL, id uuid NOT NULL, usage_revision_id uuid NOT NULL, slice_key text NOT NULL, kind text NOT NULL CHECK (kind IN ('included', 'billable', 'unresolved')), quantity numeric(38,0) NOT NULL CHECK (quantity >= 0), reservation_part_id uuid, pool_id uuid, grant_id uuid, binding_window_id uuid, consent_window_id uuid, basis_ref jsonb, payer_ref jsonb, reason text,
  PRIMARY KEY (space_id, id), UNIQUE (space_id, id, usage_revision_id), UNIQUE (space_id, usage_revision_id, slice_key, kind), FOREIGN KEY (space_id, usage_revision_id) REFERENCES trf_usage_revisions(space_id, id), FOREIGN KEY (space_id, reservation_part_id) REFERENCES trf_reservation_parts(space_id, id), FOREIGN KEY (space_id, pool_id) REFERENCES trf_pool_balances(space_id, pool_id), FOREIGN KEY (space_id, pool_id, grant_id) REFERENCES trf_grants(space_id, pool_id, id), FOREIGN KEY (space_id, pool_id, binding_window_id) REFERENCES trf_binding_windows(space_id, pool_id, id), FOREIGN KEY (space_id, consent_window_id) REFERENCES trf_consent_windows(space_id, id),
  CHECK (kind <> 'included' OR (pool_id IS NOT NULL AND basis_ref IS NOT NULL)), CHECK (kind <> 'billable' OR (consent_window_id IS NOT NULL AND basis_ref IS NOT NULL AND payer_ref IS NOT NULL)), CHECK (kind <> 'unresolved' OR reason IS NOT NULL)
);
CREATE INDEX trf_usage_allocation_basis ON trf_usage_allocations (space_id, basis_ref, payer_ref, usage_revision_id);
CREATE TABLE trf_resolutions (
  space_id uuid NOT NULL, id uuid NOT NULL, allocation_id uuid NOT NULL, usage_revision_id uuid NOT NULL, resolution_ref text NOT NULL, source_ref jsonb NOT NULL, quantity numeric(38,0) NOT NULL CHECK (quantity > 0), disposition text NOT NULL CHECK (disposition = 'platform_absorbed'), reason_ref jsonb NOT NULL, evidence_ref jsonb NOT NULL, evidence_digest text NOT NULL CHECK (evidence_digest ~ '^[0-9a-f]{64}$'), reviewer_ref jsonb NOT NULL, decided_at timestamptz NOT NULL DEFAULT clock_timestamp(),
  PRIMARY KEY (space_id, id), UNIQUE (space_id, resolution_ref), UNIQUE (space_id, allocation_id), FOREIGN KEY (space_id, allocation_id, usage_revision_id) REFERENCES trf_usage_allocations(space_id, id, usage_revision_id), FOREIGN KEY (space_id, usage_revision_id) REFERENCES trf_usage_revisions(space_id, id)
);
CREATE TABLE trf_seat_allocations (
  space_id uuid NOT NULL, id uuid NOT NULL, pool_id uuid NOT NULL, member_ref jsonb NOT NULL, acquired_at timestamptz NOT NULL, released_at timestamptz, acquire_key text NOT NULL CHECK (acquire_key <> ''), release_key text CHECK (release_key <> ''),
  PRIMARY KEY (space_id, id), UNIQUE (space_id, pool_id, id), FOREIGN KEY (space_id, pool_id) REFERENCES trf_pool_balances(space_id, pool_id), CHECK ((released_at IS NULL) = (release_key IS NULL)), CHECK (released_at >= acquired_at)
);
CREATE UNIQUE INDEX trf_seat_active_member ON trf_seat_allocations (space_id, pool_id, member_ref) WHERE released_at IS NULL;
CREATE TABLE trf_movements (
  space_id uuid NOT NULL REFERENCES trf_spaces(id), effect_key text NOT NULL, kind text NOT NULL, source_ref jsonb NOT NULL, reservation_part_id uuid, usage_revision_id uuid, transfer_ref text, pool_id uuid, grant_id uuid, binding_window_id uuid, consent_window_id uuid, seat_id uuid, delta_granted numeric(38,0) NOT NULL DEFAULT 0, delta_held numeric(38,0) NOT NULL DEFAULT 0, delta_used numeric(38,0) NOT NULL DEFAULT 0, delta_expired numeric(38,0) NOT NULL DEFAULT 0, cap_held_delta numeric(38,0) NOT NULL DEFAULT 0, cap_used_delta numeric(38,0) NOT NULL DEFAULT 0, limit_held_delta numeric(38,0) NOT NULL DEFAULT 0, limit_used_delta numeric(38,0) NOT NULL DEFAULT 0, effective_at timestamptz NOT NULL DEFAULT clock_timestamp(), posted_at timestamptz NOT NULL DEFAULT clock_timestamp(), delta_frozen numeric(38,0) NOT NULL DEFAULT 0,
  PRIMARY KEY (space_id, effect_key), FOREIGN KEY (space_id, pool_id) REFERENCES trf_pool_balances(space_id, pool_id), FOREIGN KEY (space_id, pool_id, grant_id) REFERENCES trf_grants(space_id, pool_id, id), FOREIGN KEY (space_id, binding_window_id) REFERENCES trf_binding_windows(space_id, id), FOREIGN KEY (space_id, pool_id, binding_window_id) REFERENCES trf_binding_windows(space_id, pool_id, id), FOREIGN KEY (space_id, consent_window_id) REFERENCES trf_consent_windows(space_id, id), CONSTRAINT trf_movement_usage_revision FOREIGN KEY (space_id, usage_revision_id) REFERENCES trf_usage_revisions(space_id, id), CONSTRAINT trf_movement_seat FOREIGN KEY (space_id, pool_id, seat_id) REFERENCES trf_seat_allocations(space_id, pool_id, id),
  CHECK (num_nonnulls(pool_id, binding_window_id, consent_window_id) > 0), CHECK (grant_id IS NULL OR pool_id IS NOT NULL), CHECK ((transfer_ref IS NOT NULL) = (kind IN ('transfer_out', 'transfer_in'))),
  CHECK (transfer_ref IS NULL OR (grant_id IS NOT NULL AND delta_held = 0 AND delta_used = 0 AND delta_expired = 0 AND cap_held_delta = 0 AND cap_used_delta = 0 AND limit_held_delta = 0 AND limit_used_delta = 0 AND ((kind = 'transfer_out' AND delta_granted < 0) OR (kind = 'transfer_in' AND delta_granted > 0)))),
  CONSTRAINT trf_movement_seat_pool CHECK (seat_id IS NULL OR (pool_id IS NOT NULL AND grant_id IS NULL))
);
CREATE UNIQUE INDEX trf_movements_transfer_side ON trf_movements (space_id, transfer_ref, kind) WHERE transfer_ref IS NOT NULL;
CREATE INDEX trf_movements_pool ON trf_movements (space_id, pool_id, grant_id, posted_at);
CREATE INDEX trf_movements_consent ON trf_movements (space_id, consent_window_id, posted_at);
CREATE TABLE trf_capacity_holds (
  id uuid PRIMARY KEY, space_id uuid NOT NULL, pool_id uuid NOT NULL, holder_ref text NOT NULL, operation_key varchar(191) NOT NULL, amount_minor numeric(38,0) NOT NULL CHECK (amount_minor > 0), version bigint NOT NULL DEFAULT 1 CHECK (version >= 1), state varchar(16) NOT NULL CHECK (state IN ('held', 'released')), released_operation_key varchar(191), created_at timestamptz NOT NULL DEFAULT now(), released_at timestamptz,
  UNIQUE (space_id, pool_id, holder_ref, operation_key), FOREIGN KEY (space_id, pool_id) REFERENCES trf_pools(space_id, id), CHECK ((state = 'released') = (released_at IS NOT NULL)), CHECK ((state = 'released') = (released_operation_key IS NOT NULL))
);
CREATE FUNCTION trf_movements_append_only() RETURNS trigger LANGUAGE plpgsql AS $$ BEGIN RAISE EXCEPTION 'Tariffler movements are append-only' USING ERRCODE = '55000'; END $$;
CREATE TRIGGER trf_movements_immutable BEFORE UPDATE OR DELETE OR TRUNCATE ON trf_movements FOR EACH STATEMENT EXECUTE FUNCTION trf_movements_append_only();
CREATE FUNCTION trf_movements_check_transfer() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
  IF NOT EXISTS (SELECT 1 FROM trf_movements AS movement JOIN trf_pool_balances AS balance ON balance.space_id = movement.space_id AND balance.pool_id = movement.pool_id WHERE movement.space_id = NEW.space_id AND movement.transfer_ref = NEW.transfer_ref HAVING count(*) = 2 AND count(DISTINCT movement.pool_id) = 2 AND count(DISTINCT balance.meter_id) = 1 AND sum(movement.delta_granted) = 0) THEN
    RAISE EXCEPTION 'Tariffler transfer requires a balanced pair across pools of one meter' USING ERRCODE = '23514';
  END IF;
  RETURN NULL;
END $$;
CREATE CONSTRAINT TRIGGER trf_movements_balanced AFTER INSERT ON trf_movements DEFERRABLE INITIALLY DEFERRED FOR EACH ROW WHEN (NEW.transfer_ref IS NOT NULL) EXECUTE FUNCTION trf_movements_check_transfer();
CREATE FUNCTION trf_check_usage_split() RETURNS trigger LANGUAGE plpgsql AS $$
DECLARE fact_revision uuid; fact_quantity numeric; allocated numeric;
BEGIN
  IF TG_ARGV[0] = 'revision' THEN fact_revision := NEW.id; ELSE fact_revision := NEW.usage_revision_id; END IF;
  SELECT quantity INTO STRICT fact_quantity FROM trf_usage_revisions WHERE space_id = NEW.space_id AND id = fact_revision;
  SELECT coalesce(sum(quantity), 0) INTO allocated FROM trf_usage_allocations WHERE space_id = NEW.space_id AND usage_revision_id = fact_revision;
  IF allocated <> fact_quantity THEN RAISE EXCEPTION 'Tariffler usage allocation must equal the full fact quantity' USING ERRCODE = '23514'; END IF;
  RETURN NULL;
END $$;
CREATE CONSTRAINT TRIGGER trf_usage_revision_split AFTER INSERT ON trf_usage_revisions DEFERRABLE INITIALLY DEFERRED FOR EACH ROW EXECUTE FUNCTION trf_check_usage_split('revision');
CREATE CONSTRAINT TRIGGER trf_usage_allocation_split AFTER INSERT ON trf_usage_allocations DEFERRABLE INITIALLY DEFERRED FOR EACH ROW EXECUTE FUNCTION trf_check_usage_split('allocation');
CREATE FUNCTION trf_usage_append_only() RETURNS trigger LANGUAGE plpgsql AS $$ BEGIN RAISE EXCEPTION 'Tariffler usage history is append-only' USING ERRCODE = '55000'; END $$;
CREATE TRIGGER trf_usage_revisions_immutable BEFORE UPDATE OR DELETE OR TRUNCATE ON trf_usage_revisions FOR EACH STATEMENT EXECUTE FUNCTION trf_usage_append_only();
CREATE TRIGGER trf_usage_allocations_immutable BEFORE UPDATE OR DELETE OR TRUNCATE ON trf_usage_allocations FOR EACH STATEMENT EXECUTE FUNCTION trf_usage_append_only();
CREATE TRIGGER trf_resolutions_immutable BEFORE UPDATE OR DELETE OR TRUNCATE ON trf_resolutions FOR EACH STATEMENT EXECUTE FUNCTION trf_usage_append_only();
CREATE TRIGGER trf_decision_snapshots_immutable BEFORE UPDATE OR DELETE OR TRUNCATE ON trf_decision_snapshots FOR EACH STATEMENT EXECUTE FUNCTION trf_usage_append_only();
CREATE TRIGGER trf_reservation_parts_immutable BEFORE UPDATE OR DELETE OR TRUNCATE ON trf_reservation_parts FOR EACH STATEMENT EXECUTE FUNCTION trf_usage_append_only();
