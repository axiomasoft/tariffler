<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Tariffler\Core\Database\CentralConnection;

return new class extends Migration
{
    public function shouldRun(): bool
    {
        // Laravel selects the migration ledger through the active connection, including its direct variant.
        $active = DB::getDefaultConnection();
        $central = CentralConnection::name();

        return $active === $central || $active === $central.'::direct';
    }

    public function up(): void
    {
        // Laravel also invokes up() for --pretend without consulting shouldRun().
        if (! $this->shouldRun()) {
            return;
        }

        $connection = DB::connection();

        if ($connection->getDriverName() !== 'pgsql') {
            throw new LogicException('Tariffler migrations require PostgreSQL.');
        }

        $connection->statement('CREATE EXTENSION IF NOT EXISTS btree_gist');
        $connection->getSchemaBuilder()->create('trf_spaces', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->text('seller_namespace');
            $table->text('seller_type');
            $table->text('seller_external_id');
            $table->text('environment');
            $table->text('namespace');
            $table->text('space_key');
            $table->bigInteger('policy_epoch')->default(0);
            $table->timestampTz('last_policy_recorded_at', 6)->nullable();
            $table->unique(
                ['seller_namespace', 'seller_type', 'seller_external_id', 'environment', 'namespace', 'space_key'],
                'trf_spaces_seller_environment_namespace_key_unique',
            );
        });
    }

    public function down(): void
    {
        if (! $this->shouldRun()) {
            $connection = CentralConnection::name();

            throw new LogicException("Tariffler rollback must use the [{$connection}] database connection.");
        }

        DB::connection()->getSchemaBuilder()->dropIfExists('trf_spaces');
    }
};
