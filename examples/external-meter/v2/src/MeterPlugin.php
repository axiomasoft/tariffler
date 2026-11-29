<?php

declare(strict_types=1);

namespace TarifflerExample\DurationMeter;

use Illuminate\Support\Facades\Config;
use Packman\Plugins\Contracts\Registry\ExtensionPlugin;
use Packman\Plugins\Data\Plugin\PluginManifest;
use Packman\Plugins\Laravel\PluginRegistrar;
use Tariffler\Quotas\Contracts\MeterDefinition;

final class MeterPlugin implements ExtensionPlugin
{
    public const string CURRENT = '2';

    public function manifest(): PluginManifest
    {
        return new PluginManifest(id: 'example.duration-meter', requires: ['tariffler.quotas']);
    }

    public function register(PluginRegistrar $registrar): void
    {
        if (Config::boolean('example-meter.disable_v1', false)) {
            SnapshotMeter::assertCanRetireV1();
        } else {
            $registrar->contributeSlot(MeterDefinition::class, 'meter-v1', MeterV1::class, key: 'meter@1');
        }
        $registrar->contributeSlot(MeterDefinition::class, 'meter-v2', MeterV2::class, key: 'meter@2');
    }
}
