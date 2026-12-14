CREATE TABLE trf_stream_windows (
  space_id uuid NOT NULL REFERENCES trf_spaces(id), id uuid NOT NULL, export_partition text NOT NULL, period_ref text NOT NULL, starts_at timestamptz NOT NULL, ends_at timestamptz NOT NULL CHECK (starts_at < ends_at), basis_refs jsonb NOT NULL CHECK (jsonb_typeof(basis_refs) = 'array'), required_inputs jsonb NOT NULL DEFAULT '[]', seller_ref jsonb, environment text, billium_source_ref jsonb, status text NOT NULL DEFAULT 'open' CHECK (status IN ('open', 'sealed')), generation integer NOT NULL DEFAULT 1 CHECK (generation > 0), dirty boolean NOT NULL DEFAULT false, sealed_out_through numeric(38,0) CHECK (sealed_out_through >= 0), input_watermark_at timestamptz CHECK (input_watermark_at >= ends_at), series_revision_digest text CHECK (series_revision_digest ~ '^[0-9a-f]{64}$'),
  PRIMARY KEY (space_id, id), UNIQUE (space_id, export_partition, period_ref)
);
CREATE INDEX trf_stream_windows_bases ON trf_stream_windows USING gin (basis_refs);
CREATE TABLE trf_window_work (
  space_id uuid NOT NULL, stream_window_id uuid NOT NULL, reservation_id uuid NOT NULL,
  PRIMARY KEY (space_id, stream_window_id, reservation_id), FOREIGN KEY (space_id, stream_window_id) REFERENCES trf_stream_windows(space_id, id), FOREIGN KEY (space_id, reservation_id) REFERENCES trf_reservations(space_id, id)
);
CREATE INDEX trf_window_work_reservation ON trf_window_work (space_id, reservation_id, stream_window_id);
CREATE TABLE trf_window_sources (
  space_id uuid NOT NULL, window_id uuid NOT NULL, input_partition text NOT NULL CHECK (input_partition <> ''), source_ref jsonb NOT NULL,
  PRIMARY KEY (space_id, input_partition), UNIQUE (space_id, window_id, input_partition, source_ref), FOREIGN KEY (space_id, window_id) REFERENCES trf_stream_windows(space_id, id)
);
CREATE TABLE trf_source_inputs (
  space_id uuid NOT NULL, window_id uuid NOT NULL, input_partition text NOT NULL CHECK (input_partition <> ''), source_ref jsonb NOT NULL, source_seq numeric(38,0) NOT NULL CHECK (source_seq > 0), input_digest text NOT NULL CHECK (input_digest ~ '^[0-9a-f]{64}$'), fact_revision_id uuid, gauge_sample_id uuid, outcome text NOT NULL CHECK (outcome <> ''),
  PRIMARY KEY (space_id, input_partition, source_seq), CONSTRAINT trf_input_gauge_position UNIQUE (space_id, input_partition, source_seq, gauge_sample_id), FOREIGN KEY (space_id, window_id) REFERENCES trf_stream_windows(space_id, id), FOREIGN KEY (space_id, window_id, input_partition, source_ref) REFERENCES trf_window_sources(space_id, window_id, input_partition, source_ref), FOREIGN KEY (space_id, fact_revision_id) REFERENCES trf_usage_revisions(space_id, id),
  CHECK (num_nonnulls(fact_revision_id, gauge_sample_id) <= 1), CONSTRAINT trf_input_gauge_outcome CHECK ((outcome = 'gauge') = (gauge_sample_id IS NOT NULL))
);
CREATE INDEX trf_source_inputs_window ON trf_source_inputs (space_id, window_id, input_partition, source_seq);
CREATE UNIQUE INDEX trf_source_inputs_fact ON trf_source_inputs (space_id, window_id, fact_revision_id) WHERE fact_revision_id IS NOT NULL;
CREATE TABLE trf_gauge_samples (
  space_id uuid NOT NULL, id uuid NOT NULL, series_ref text NOT NULL CHECK (series_ref <> ''), meter_id uuid NOT NULL, sample_key text NOT NULL CHECK (sample_key <> ''), revision integer NOT NULL CHECK (revision > 0), predecessor_id uuid, predecessor_digest text, input_partition text NOT NULL, source_seq numeric(38,0) NOT NULL CHECK (source_seq > 0), observation_seq numeric(38,0) NOT NULL CHECK (observation_seq > 0 AND observation_seq <= source_seq), event_at timestamptz NOT NULL, state text NOT NULL, byte_level numeric(38,0), correction_ref jsonb, digest text NOT NULL CHECK (digest ~ '^[0-9a-f]{64}$'),
  PRIMARY KEY (space_id, id), UNIQUE (space_id, series_ref, sample_key, revision), UNIQUE (space_id, series_ref, sample_key, event_at, id, digest), UNIQUE (space_id, input_partition, source_seq, id), FOREIGN KEY (space_id, meter_id) REFERENCES trf_meters(space_id, id), FOREIGN KEY (space_id, series_ref, sample_key, event_at, predecessor_id, predecessor_digest) REFERENCES trf_gauge_samples(space_id, series_ref, sample_key, event_at, id, digest), FOREIGN KEY (space_id, input_partition, source_seq, id) REFERENCES trf_source_inputs(space_id, input_partition, source_seq, gauge_sample_id) DEFERRABLE INITIALLY DEFERRED,
  CHECK ((revision = 1 AND state = 'active' AND num_nonnulls(predecessor_id, predecessor_digest) = 0) OR (revision > 1 AND num_nonnulls(predecessor_id, predecessor_digest) = 2)), CHECK ((state = 'active' AND byte_level IS NOT NULL AND byte_level >= 0) OR (state = 'retracted' AND byte_level IS NULL))
);
CREATE UNIQUE INDEX trf_gauge_predecessor ON trf_gauge_samples (space_id, predecessor_id) WHERE predecessor_id IS NOT NULL;
CREATE INDEX trf_gauge_event_order ON trf_gauge_samples (space_id, series_ref, event_at, source_seq);
ALTER TABLE trf_source_inputs ADD CONSTRAINT trf_input_gauge_sample FOREIGN KEY (space_id, input_partition, source_seq, gauge_sample_id) REFERENCES trf_gauge_samples(space_id, input_partition, source_seq, id) DEFERRABLE INITIALLY DEFERRED;
CREATE TABLE trf_source_attestations (
  space_id uuid NOT NULL, window_id uuid NOT NULL, input_partition text NOT NULL CHECK (input_partition <> ''), source_ref jsonb NOT NULL, generation integer NOT NULL CHECK (generation > 0), first_seq numeric(38,0), last_seq numeric(38,0), count numeric(38,0) NOT NULL, digest text NOT NULL CHECK (digest ~ '^[0-9a-f]{64}$'), watermark timestamptz NOT NULL, repair_ref jsonb,
  PRIMARY KEY (space_id, window_id, input_partition, generation), FOREIGN KEY (space_id, window_id) REFERENCES trf_stream_windows(space_id, id), FOREIGN KEY (space_id, window_id, input_partition, source_ref) REFERENCES trf_window_sources(space_id, window_id, input_partition, source_ref),
  CHECK ((count = 0 AND first_seq IS NULL AND last_seq IS NULL) OR (count > 0 AND first_seq IS NOT NULL AND last_seq IS NOT NULL AND first_seq > 0 AND count = last_seq - first_seq + 1))
);
CREATE TABLE trf_outbox_sequences (
  space_id uuid NOT NULL, window_id uuid NOT NULL, out_through numeric(38,0) NOT NULL DEFAULT 0 CHECK (out_through >= 0),
  PRIMARY KEY (space_id, window_id), FOREIGN KEY (space_id, window_id) REFERENCES trf_stream_windows(space_id, id)
);
CREATE TABLE trf_outbox (
  space_id uuid NOT NULL, id uuid NOT NULL, window_id uuid NOT NULL, out_seq numeric(38,0) NOT NULL CHECK (out_seq > 0), line_key text NOT NULL, source_ref jsonb NOT NULL, fact_id text NOT NULL CHECK (fact_id = line_key), export_revision numeric(38,0) NOT NULL CHECK (export_revision > 0), usage_revision_id uuid NOT NULL, mapping_ref text NOT NULL, quantity numeric(38,0) NOT NULL CHECK (quantity >= 0), payload jsonb NOT NULL CHECK (jsonb_typeof(payload) = 'object'), digest text NOT NULL CHECK (digest ~ '^[0-9a-f]{64}$'),
  PRIMARY KEY (space_id, id), UNIQUE (space_id, window_id, out_seq), UNIQUE (space_id, source_ref, fact_id, export_revision), FOREIGN KEY (space_id, window_id) REFERENCES trf_stream_windows(space_id, id), FOREIGN KEY (space_id, usage_revision_id) REFERENCES trf_usage_revisions(space_id, id)
);
CREATE INDEX trf_outbox_window_lines ON trf_outbox (space_id, window_id, line_key, export_revision DESC);
CREATE TABLE trf_window_manifests (
  space_id uuid NOT NULL, window_id uuid NOT NULL, generation integer NOT NULL CHECK (generation > 0), prior_digest text CHECK (prior_digest ~ '^[0-9a-f]{64}$'), zero_billable boolean NOT NULL, bills_count numeric(38,0) NOT NULL CHECK (bills_count >= 0 AND bills_count <= out_through), out_through numeric(38,0) NOT NULL, effective_revisions_digest text NOT NULL CHECK (effective_revisions_digest ~ '^[0-9a-f]{64}$'), digest text NOT NULL CHECK (digest ~ '^[0-9a-f]{64}$'), payload jsonb NOT NULL CHECK (jsonb_typeof(payload) = 'object'),
  PRIMARY KEY (space_id, window_id, generation), FOREIGN KEY (space_id, window_id) REFERENCES trf_stream_windows(space_id, id), CHECK ((generation = 1) = (prior_digest IS NULL)), CHECK (zero_billable = (out_through = 0))
);
CREATE TABLE trf_window_series (
  space_id uuid NOT NULL, window_id uuid NOT NULL, series_ref text NOT NULL CHECK (series_ref <> ''), meter_id uuid NOT NULL, source_ref jsonb NOT NULL, basis_ref text NOT NULL CHECK (basis_ref <> ''), metric text NOT NULL CHECK (metric IN ('time_weighted_avg', 'peak', 'latest')), dirty boolean NOT NULL DEFAULT true, revision_digest text CHECK (revision_digest ~ '^[0-9a-f]{64}$'), pending_input_windows jsonb NOT NULL DEFAULT '[]' CHECK (jsonb_typeof(pending_input_windows) = 'array'),
  PRIMARY KEY (space_id, window_id, series_ref), FOREIGN KEY (space_id, window_id) REFERENCES trf_stream_windows(space_id, id), FOREIGN KEY (space_id, meter_id) REFERENCES trf_meters(space_id, id)
);
CREATE INDEX trf_window_series_lookup ON trf_window_series (space_id, series_ref, window_id);
CREATE TRIGGER trf_window_sources_immutable BEFORE UPDATE OR DELETE OR TRUNCATE ON trf_window_sources FOR EACH STATEMENT EXECUTE FUNCTION trf_usage_append_only();
CREATE TRIGGER trf_source_inputs_immutable BEFORE UPDATE OR DELETE OR TRUNCATE ON trf_source_inputs FOR EACH STATEMENT EXECUTE FUNCTION trf_usage_append_only();
CREATE TRIGGER trf_outbox_immutable BEFORE UPDATE OR DELETE OR TRUNCATE ON trf_outbox FOR EACH STATEMENT EXECUTE FUNCTION trf_usage_append_only();
CREATE TRIGGER trf_window_manifests_immutable BEFORE UPDATE OR DELETE OR TRUNCATE ON trf_window_manifests FOR EACH STATEMENT EXECUTE FUNCTION trf_usage_append_only();
CREATE TRIGGER trf_gauge_samples_immutable BEFORE UPDATE OR DELETE OR TRUNCATE ON trf_gauge_samples FOR EACH STATEMENT EXECUTE FUNCTION trf_usage_append_only();
CREATE FUNCTION trf_guard_source_attestation_update() RETURNS trigger LANGUAGE plpgsql AS $$
DECLARE published_generation integer;
BEGIN
  SELECT CASE WHEN sealed_out_through IS NOT NULL THEN generation ELSE 0 END INTO STRICT published_generation FROM trf_stream_windows WHERE space_id = OLD.space_id AND id = OLD.window_id FOR NO KEY UPDATE;
  IF OLD.generation <> published_generation + 1 OR ROW(OLD.space_id, OLD.window_id, OLD.input_partition, OLD.generation, OLD.source_ref) IS DISTINCT FROM ROW(NEW.space_id, NEW.window_id, NEW.input_partition, NEW.generation, NEW.source_ref) OR NEW.last_seq IS NULL OR NEW.watermark < OLD.watermark OR (OLD.last_seq IS NOT NULL AND (NEW.first_seq IS DISTINCT FROM OLD.first_seq OR NEW.last_seq <= OLD.last_seq)) THEN
    RAISE EXCEPTION 'Only a pending source attestation can extend its range' USING ERRCODE = '55000';
  END IF;
  RETURN NEW;
END $$;
CREATE TRIGGER trf_source_attestations_extend BEFORE UPDATE ON trf_source_attestations FOR EACH ROW EXECUTE FUNCTION trf_guard_source_attestation_update();
CREATE TRIGGER trf_source_attestations_immutable BEFORE DELETE OR TRUNCATE ON trf_source_attestations FOR EACH STATEMENT EXECUTE FUNCTION trf_usage_append_only();
