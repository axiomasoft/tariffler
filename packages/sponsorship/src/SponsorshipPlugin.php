<?php

declare(strict_types=1);

namespace Tariffler\Sponsorship;

use Packman\Plugins\Contracts\Registry\ExtensionPlugin;
use Packman\Plugins\Data\Plugin\PluginManifest;
use Packman\Plugins\Laravel\PluginRegistrar;
use Tariffler\Core\Contracts\CoverageContributor;
use Tariffler\Sponsorship\Coverage\DelegatedCoverage;

final class SponsorshipPlugin implements ExtensionPlugin
{
    public function manifest(): PluginManifest
    {
        return new PluginManifest(id: 'tariffler.sponsorship', requires: ['tariffler.core'], databases: ['pgsql']);
    }

    public function register(PluginRegistrar $registrar): void
    {
        $registrar->contributeSlot(CoverageContributor::class, 'tariffler.sponsorship', DelegatedCoverage::class);
    }
}
