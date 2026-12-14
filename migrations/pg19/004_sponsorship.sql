CREATE TABLE trf_coverages (
  id uuid NOT NULL, space_id uuid NOT NULL, coverage_key text NOT NULL CHECK (coverage_key <> ''), revision integer NOT NULL CHECK (revision > 0), segment integer NOT NULL CHECK (segment > 0), sponsor_assignment_id uuid NOT NULL, from_ref jsonb NOT NULL, beneficiary_ref jsonb NOT NULL, service_context text CHECK (service_context <> ''), feature_selector text NOT NULL CHECK (feature_selector <> ''), mode text NOT NULL CHECK (mode = 'delegated'), priority integer NOT NULL, delegable boolean NOT NULL, included_basis_ref jsonb, overage_basis_ref jsonb, payer_ref jsonb, relationship_evidence jsonb NOT NULL, valid tstzrange NOT NULL, known int8range NOT NULL, recorded_at timestamptz NOT NULL,
  PRIMARY KEY (space_id, id), FOREIGN KEY (space_id, sponsor_assignment_id) REFERENCES trf_assignments (space_id, id) ON DELETE RESTRICT, UNIQUE (space_id, coverage_key, revision, segment),
  EXCLUDE USING gist (space_id WITH =, coverage_key WITH =, valid WITH &&, known WITH &&), CHECK ((overage_basis_ref IS NULL) = (payer_ref IS NULL)),
  CHECK (NOT isempty(valid) AND lower_inc(valid) AND isfinite(lower(valid)) AND NOT upper_inc(valid) AND (upper_inf(valid) OR isfinite(upper(valid)))), CHECK (NOT isempty(known) AND lower_inc(known) AND lower(known) > 0 AND NOT upper_inc(known))
);
CREATE INDEX trf_coverages_beneficiary ON trf_coverages (space_id, beneficiary_ref, service_context, feature_selector);
CREATE INDEX trf_coverages_from ON trf_coverages (space_id, from_ref, valid);
