<?php

declare(strict_types=1);

namespace Tariffler\Quotas;

use Illuminate\Support\ServiceProvider;
use Packman\Plugins\Laravel\ExtensionRegistrar;
use Packman\Schema\Contracts\Migration\SchemaSetProvider;
use Tariffler\Quotas\Console\SweepReservationsCommand;
use Tariffler\Quotas\Contracts\BillableFeed;
use Tariffler\Quotas\Delivery\DatabaseBillableFeed;
use Tariffler\Quotas\Storage\QuotaStore;
use Tariffler\Quotas\Storage\StreamStore;
use Tariffler\Quotas\Storage\UsageStore;
use Tariffler\Quotas\Usage\CorrectUsage;
use Tariffler\Quotas\Usage\DispatchReservation;
use Tariffler\Quotas\Usage\ReserveUsage;
use Tariffler\Quotas\Usage\SettleUsage;

final class QuotasServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        ExtensionRegistrar::builtInFor($this->app, QuotasPlugin::class);
        if (interface_exists(SchemaSetProvider::class)) {
            $this->app->tag([QuotasSchemaSets::class], SchemaSetProvider::class);
        }
        $this->app->singleton(QuotaStore::class);
        $this->app->singleton(UsageStore::class);
        $this->app->singleton(StreamStore::class);
        foreach ([ReserveUsage::class, DispatchReservation::class, SettleUsage::class, CorrectUsage::class] as $service) {
            $this->app->scoped($service);
        }
        $this->app->singleton(BillableFeed::class, DatabaseBillableFeed::class);
    }

    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $this->commands([SweepReservationsCommand::class]);
        }
        if (config('packman.schema.auto_load_migrations', true) === true) {
            $this->loadMigrationsFrom(__DIR__.'/../database/migrations');
        }
    }
}
