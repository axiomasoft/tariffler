<?php

declare(strict_types=1);

namespace Tariffler\Quotas;

use Illuminate\Support\ServiceProvider;
use Packman\Plugins\Laravel\ExtensionRegistrar;
use Tariffler\Quotas\Contracts\BillableFeed;
use Tariffler\Quotas\Delivery\DatabaseBillableFeed;
use Tariffler\Quotas\Storage\QuotaStore;
use Tariffler\Quotas\Storage\StreamStore;
use Tariffler\Quotas\Storage\UsageStore;

final class QuotasServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        ExtensionRegistrar::builtInFor($this->app, QuotasPlugin::class);
        $this->app->singleton(QuotaStore::class);
        $this->app->singleton(UsageStore::class);
        $this->app->singleton(StreamStore::class);
        $this->app->singleton(BillableFeed::class, DatabaseBillableFeed::class);
    }

    public function boot(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/../database/migrations');
    }
}
