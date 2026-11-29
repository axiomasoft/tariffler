<?php

declare(strict_types=1);

namespace TarifflerExample\DurationMeter;

use Illuminate\Support\ServiceProvider;
use Packman\Plugins\Laravel\ExtensionRegistrar;

final class MeterServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        ExtensionRegistrar::builtInFor($this->app, MeterPlugin::class);
    }
}
