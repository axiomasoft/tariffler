<?php

declare(strict_types=1);

namespace Tariffler\Sponsorship;

use Packman\Extensions\Concerns\Persistence\OwnsSchema;
use Packman\Extensions\Contracts\Persistence\WithSchema;
use Packman\Plugins\Contracts\Registry\ExtensionPlugin;
use Packman\Plugins\Data\Plugin\PluginManifest;
use Packman\Plugins\Laravel\PluginRegistrar;
use Tariffler\Core\Contracts\CoverageContributor;
use Tariffler\Sponsorship\Coverage\DelegatedCoverage;

final class SponsorshipPlugin implements ExtensionPlugin, WithSchema
{
    use OwnsSchema;

    public function manifest(): PluginManifest
    {
        return new PluginManifest(id: 'tariffler.sponsorship', requires: ['tariffler.core'], databases: ['pgsql']);
    }

    public function migrationPath(): string
    {
        return dirname(__DIR__).'/database/migrations';
    }

    /** @return list<class-string> */
    public function schemaSetProviders(): array
    {
        return [SponsorshipSchemaSets::class];
    }

    public function register(PluginRegistrar $registrar): void
    {
        $registrar->contributeSlot(CoverageContributor::class, 'tariffler.sponsorship', DelegatedCoverage::class);
    }
}
