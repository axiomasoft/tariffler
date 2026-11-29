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
        $active = DB::getDefaultConnection();

        return $active === $central || $active === explode('::', $central, 2)[0].'::direct';
    }

    public function up(): void
    {
        if (! $this->shouldRun()) {
            return;
        }

        $database = CentralConnection::database(direct: str_ends_with(DB::getDefaultConnection(), '::direct'));
        $grammar = $database->getQueryGrammar();
        // wrapTable applies this connection's Laravel table prefix to every identifier.
        $coverages = $grammar->wrapTable('trf_coverages');
        $assignments = $grammar->wrapTable('trf_assignments');
        $beneficiaryIndex = $grammar->wrapTable('trf_coverages_beneficiary');
        $fromIndex = $grammar->wrapTable('trf_coverages_from');
        $database->statement(<<<SQL
            CREATE TABLE $coverages (
                id uuid NOT NULL,
                space_id uuid NOT NULL,
                coverage_key text NOT NULL CHECK (coverage_key <> ''),
                revision integer NOT NULL CHECK (revision > 0),
                segment integer NOT NULL CHECK (segment > 0),
                sponsor_assignment_id uuid NOT NULL,
                from_ref jsonb NOT NULL,
                beneficiary_ref jsonb NOT NULL,
                service_context text CHECK (service_context <> ''),
                feature_selector text NOT NULL CHECK (feature_selector <> ''),
                mode text NOT NULL CHECK (mode = 'delegated'),
                priority integer NOT NULL,
                delegable boolean NOT NULL,
                included_basis_ref jsonb,
                overage_basis_ref jsonb,
                payer_ref jsonb,
                relationship_evidence jsonb NOT NULL,
                valid tstzrange NOT NULL,
                known int8range NOT NULL,
                recorded_at timestamptz NOT NULL,
                PRIMARY KEY (space_id, id),
                FOREIGN KEY (space_id, sponsor_assignment_id) REFERENCES $assignments (space_id, id) ON DELETE RESTRICT,
                UNIQUE (space_id, coverage_key, revision, segment),
                EXCLUDE USING gist (space_id WITH =, coverage_key WITH =, valid WITH &&, known WITH &&),
                CHECK ((overage_basis_ref IS NULL) = (payer_ref IS NULL)),
                CHECK (NOT isempty(valid) AND lower_inc(valid) AND isfinite(lower(valid))
                    AND NOT upper_inc(valid) AND (upper_inf(valid) OR isfinite(upper(valid)))),
                CHECK (NOT isempty(known) AND lower_inc(known) AND lower(known) > 0 AND NOT upper_inc(known))
            )
            SQL);
        $database->statement("CREATE INDEX $beneficiaryIndex ON $coverages (space_id, beneficiary_ref, service_context, feature_selector)");
        $database->statement("CREATE INDEX $fromIndex ON $coverages (space_id, from_ref, valid)");
    }

    public function down(): void
    {
        if (! $this->shouldRun()) {
            throw new LogicException('Tariffler sponsorship rollback must use the central database connection.');
        }

        CentralConnection::database(direct: str_ends_with(DB::getDefaultConnection(), '::direct'))
            ->getSchemaBuilder()->dropIfExists('trf_coverages');
    }
};
