<?php

declare(strict_types=1);

namespace Tariffler\Sponsorship;

use Illuminate\Support\ServiceProvider;
use Packman\Plugins\Laravel\ExtensionRegistrar;
use Packman\Schema\Contracts\Migration\SchemaSetProvider;

final class SponsorshipServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        ExtensionRegistrar::builtInFor($this->app, SponsorshipPlugin::class);
        if (interface_exists(SchemaSetProvider::class)) {
            $this->app->tag([SponsorshipSchemaSets::class], SchemaSetProvider::class);
        }
    }

    public function boot(): void
    {
        if (config('packman.schema.auto_load_migrations', true) === true) {
            $this->loadMigrationsFrom(__DIR__.'/../database/migrations');
        }
    }
}
