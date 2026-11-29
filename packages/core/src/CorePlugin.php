<?php

declare(strict_types=1);

namespace Tariffler\Core;

use Packman\Extensions\Concerns\Persistence\OwnsSchema;
use Packman\Extensions\Contracts\Persistence\WithSchema;
use Packman\Plugins\Contracts\Registry\ExtensionPlugin;
use Packman\Plugins\Data\Plugin\PluginManifest;
use Packman\Plugins\Enums\Contributions\SlotKind;
use Packman\Plugins\Laravel\PluginRegistrar;
use Tariffler\Core\Catalog\BuiltinFeatureEvaluator;
use Tariffler\Core\Contracts\CoverageContributor;
use Tariffler\Core\Contracts\FeatureEvaluator;

final class CorePlugin implements ExtensionPlugin, WithSchema
{
    use OwnsSchema;

    public function manifest(): PluginManifest
    {
        return new PluginManifest(id: 'tariffler.core', databases: ['pgsql']);
    }

    public function migrationPath(): string
    {
        return dirname(__DIR__).'/database/migrations';
    }

    /** @return list<class-string> */
    public function schemaSetProviders(): array
    {
        return [CoreSchemaSets::class];
    }

    public function register(PluginRegistrar $registrar): void
    {
        $registrar->defineSlot(CoverageContributor::class, SlotKind::Contributor);
        $registrar->defineSlot(FeatureEvaluator::class, SlotKind::Handler);
        $registrar->contributeSlot(
            FeatureEvaluator::class,
            BuiltinFeatureEvaluator::ID,
            BuiltinFeatureEvaluator::class,
            key: BuiltinFeatureEvaluator::ID.'@'.BuiltinFeatureEvaluator::VERSION,
        );
    }
}
