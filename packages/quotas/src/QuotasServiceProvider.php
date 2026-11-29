<?php

declare(strict_types=1);

namespace Tariffler\Quotas;

use Illuminate\Support\ServiceProvider;
use Packman\Plugins\Laravel\ExtensionRegistrar;
use Tariffler\Quotas\Storage\QuotaStore;

final class QuotasServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        ExtensionRegistrar::builtInFor($this->app, QuotasPlugin::class);
        $this->app->singleton(QuotaStore::class);
    }

    public function boot(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/../database/migrations');
    }
}
