<?php

declare(strict_types=1);

namespace Tariffler\Quotas;

use Packman\Plugins\Contracts\Registry\ExtensionPlugin;
use Packman\Plugins\Data\Plugin\PluginManifest;
use Packman\Plugins\Enums\Contributions\SlotKind;
use Packman\Plugins\Laravel\PluginRegistrar;
use Tariffler\Quotas\Contracts\MeterDefinition;

final class QuotasPlugin implements ExtensionPlugin
{
    public function manifest(): PluginManifest
    {
        return new PluginManifest(id: 'tariffler.quotas', requires: ['tariffler.core'], databases: ['pgsql']);
    }

    public function register(PluginRegistrar $registrar): void
    {
        $registrar->defineSlot(MeterDefinition::class, SlotKind::Handler);
    }
}
