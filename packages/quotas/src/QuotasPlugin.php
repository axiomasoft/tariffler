<?php

declare(strict_types=1);

namespace Tariffler\Quotas;

use Packman\Extensions\Concerns\Persistence\OwnsSchema;
use Packman\Extensions\Contracts\Persistence\WithSchema;
use Packman\Plugins\Contracts\Registry\ExtensionPlugin;
use Packman\Plugins\Data\Plugin\PluginManifest;
use Packman\Plugins\Enums\Contributions\SlotKind;
use Packman\Plugins\Laravel\PluginRegistrar;
use Tariffler\Quotas\Contracts\MeterDefinition;

final class QuotasPlugin implements ExtensionPlugin, WithSchema
{
    use OwnsSchema;

    public function manifest(): PluginManifest
    {
        return new PluginManifest(id: 'tariffler.quotas', requires: ['tariffler.core'], databases: ['pgsql']);
    }

    public function migrationPath(): string
    {
        return dirname(__DIR__).'/database/migrations';
    }

    /** @return list<class-string> */
    public function schemaSetProviders(): array
    {
        return [QuotasSchemaSets::class];
    }

    public function register(PluginRegistrar $registrar): void
    {
        $registrar->defineSlot(MeterDefinition::class, SlotKind::Handler);
    }
}
