<?php

declare(strict_types=1);

namespace Tariffler\Core;

use Illuminate\Support\ServiceProvider;
use Packman\Plugins\Laravel\ExtensionRegistrar;

final class TarifflerServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/tariffler.php', 'tariffler');
        ExtensionRegistrar::builtInFor($this->app, CorePlugin::class);
    }

    public function boot(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/../database/migrations');
    }
}
