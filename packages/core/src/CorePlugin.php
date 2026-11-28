<?php

declare(strict_types=1);

namespace Tariffler\Core;

use Packman\Plugins\Contracts\Registry\ExtensionPlugin;
use Packman\Plugins\Data\Plugin\PluginManifest;
use Packman\Plugins\Laravel\PluginRegistrar;

final class CorePlugin implements ExtensionPlugin
{
    public function manifest(): PluginManifest
    {
        return new PluginManifest(id: 'tariffler.core', databases: ['pgsql']);
    }

    public function register(PluginRegistrar $registrar): void {}
}
