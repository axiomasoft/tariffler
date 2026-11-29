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
            ALTER TABLE {trf_consents} ADD COLUMN price_ref jsonb, ADD COLUMN billing_route_version text,
                ADD CHECK ((price_ref IS NULL) = (billing_route_version IS NULL));

            CREATE TABLE {trf_decision_snapshots} (
                space_id uuid NOT NULL REFERENCES {trf_spaces}(id),
                id uuid NOT NULL,
                format_version integer NOT NULL CHECK (format_version > 0),
                effective_at timestamptz NOT NULL,
                known_seq bigint NOT NULL CHECK (known_seq >= 0),
                original_basis_ref text NOT NULL,
                period_ref text NOT NULL,
                body jsonb NOT NULL,
                digest text NOT NULL CHECK (digest ~ '^[0-9a-f]{64}$'),
                PRIMARY KEY (space_id, id)
            );
            CREATE INDEX {trf_snapshots_basis_period} ON {trf_decision_snapshots}
                (space_id, original_basis_ref, period_ref);

            CREATE TABLE {trf_reservations} (
                space_id uuid NOT NULL REFERENCES {trf_spaces}(id),
                id uuid NOT NULL,
                source_ref jsonb NOT NULL,
                operation_key text NOT NULL,
                work_ref text NOT NULL,
                snapshot_id uuid NOT NULL,
                state text NOT NULL CHECK (state IN
                    ('held', 'dispatching', 'pending_reconciliation', 'settled', 'released', 'expired')),
                dispatch_attempt text,
                lease_until timestamptz NOT NULL,
                fence bigint NOT NULL CHECK (fence > 0),
                state_version bigint NOT NULL CHECK (state_version > 0),
                PRIMARY KEY (space_id, id),
                UNIQUE (space_id, source_ref, operation_key),
                FOREIGN KEY (space_id, snapshot_id) REFERENCES {trf_decision_snapshots}(space_id, id),
                CHECK (state NOT IN ('dispatching', 'pending_reconciliation', 'settled') OR dispatch_attempt IS NOT NULL),
                CHECK (state NOT IN ('held', 'expired') OR dispatch_attempt IS NULL)
            );
            CREATE INDEX {trf_reservations_lease} ON {trf_reservations} (lease_until, id)
                WHERE state IN ('held', 'dispatching');
            CREATE INDEX {trf_reservations_pending} ON {trf_reservations} (space_id, source_ref, state, id)
                WHERE state = 'pending_reconciliation';

            CREATE TABLE {trf_reservation_parts} (
                space_id uuid NOT NULL,
                id uuid NOT NULL,
                reservation_id uuid NOT NULL,
                ordinal integer NOT NULL CHECK (ordinal > 0),
                meter_id uuid NOT NULL,
                pool_id uuid,
                grant_id uuid,
                binding_window_id uuid,
                consent_window_id uuid,
                included_max numeric(38,0) NOT NULL CHECK (included_max >= 0),
                billable_max numeric(38,0) NOT NULL CHECK (billable_max >= 0),
                PRIMARY KEY (space_id, id),
                UNIQUE (space_id, reservation_id, ordinal),
                FOREIGN KEY (space_id, reservation_id) REFERENCES {trf_reservations}(space_id, id),
                FOREIGN KEY (space_id, meter_id) REFERENCES {trf_meters}(space_id, id),
                FOREIGN KEY (space_id, pool_id, meter_id) REFERENCES {trf_pools}(space_id, id, meter_id),
                FOREIGN KEY (space_id, pool_id, grant_id) REFERENCES {trf_grants}(space_id, pool_id, id),
                FOREIGN KEY (space_id, binding_window_id) REFERENCES {trf_binding_windows}(space_id, id),
                FOREIGN KEY (space_id, pool_id, binding_window_id) REFERENCES {trf_binding_windows}(space_id, pool_id, id),
                FOREIGN KEY (space_id, consent_window_id) REFERENCES {trf_consent_windows}(space_id, id),
                CHECK (
                    (included_max > 0 AND billable_max = 0 AND pool_id IS NOT NULL AND consent_window_id IS NULL)
                    OR (included_max = 0 AND billable_max > 0 AND consent_window_id IS NOT NULL
                        AND num_nonnulls(pool_id, grant_id, binding_window_id) = 0)
                )
            );

            CREATE TABLE {trf_stream_windows} (
                space_id uuid NOT NULL REFERENCES {trf_spaces}(id),
                id uuid NOT NULL,
                export_partition text NOT NULL,
                period_ref text NOT NULL,
                starts_at timestamptz NOT NULL,
                ends_at timestamptz NOT NULL CHECK (starts_at < ends_at),
                basis_refs jsonb NOT NULL CHECK (jsonb_typeof(basis_refs) = 'array'),
                required_inputs jsonb NOT NULL DEFAULT '[]',
                seller_ref jsonb,
                environment text,
                billium_source_ref jsonb,
                status text NOT NULL DEFAULT 'open' CHECK (status IN ('open', 'sealed')),
                generation integer NOT NULL DEFAULT 1 CHECK (generation > 0),
                dirty boolean NOT NULL DEFAULT false,
                PRIMARY KEY (space_id, id),
                UNIQUE (space_id, export_partition, period_ref)
            );
            CREATE INDEX {trf_stream_windows_bases} ON {trf_stream_windows} USING gin (basis_refs);

            CREATE TABLE {trf_window_work} (
                space_id uuid NOT NULL,
                stream_window_id uuid NOT NULL,
                reservation_id uuid NOT NULL,
                PRIMARY KEY (space_id, stream_window_id, reservation_id),
                FOREIGN KEY (space_id, stream_window_id) REFERENCES {trf_stream_windows}(space_id, id),
                FOREIGN KEY (space_id, reservation_id) REFERENCES {trf_reservations}(space_id, id)
            );
            CREATE INDEX {trf_window_work_reservation} ON {trf_window_work} (space_id, reservation_id, stream_window_id);
            SQL);
    }

    public function down(): void
    {
        if (! $this->shouldRun()) {
            throw new LogicException('Tariffler rollback must use the central database connection.');
        }

        $this->sql(<<<'SQL'
            DROP TABLE {trf_window_work}, {trf_stream_windows}, {trf_reservation_parts}, {trf_reservations}, {trf_decision_snapshots};
            ALTER TABLE {trf_consents} DROP COLUMN price_ref, DROP COLUMN billing_route_version;
            SQL);
    }

    private function sql(string $statement): void
    {
        $database = CentralConnection::database(direct: str_ends_with(DB::getDefaultConnection(), '::direct'));
        $grammar = $database->getQueryGrammar();
        foreach (explode(';', $statement) as $sql) {
            if (trim($sql) === '') {
                continue;
            }
            $database->statement(preg_replace_callback(
                '/\{(trf_[a-z_]+)\}/',
                static fn (array $match): string => $grammar->wrapTable($match[1]),
                $sql,
            ) ?? throw new LogicException('Could not wrap reservation SQL identifiers.'));
        }
    }
};
