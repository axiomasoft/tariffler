<?php

declare(strict_types=1);

namespace Tariffler\Core;

use Packman\Plugins\Contracts\Registry\ExtensionPlugin;
use Packman\Plugins\Data\Plugin\PluginManifest;
use Packman\Plugins\Enums\Contributions\SlotKind;
use Packman\Plugins\Laravel\PluginRegistrar;
use Tariffler\Core\Catalog\BuiltinFeatureEvaluator;
use Tariffler\Core\Contracts\CoverageContributor;
use Tariffler\Core\Contracts\FeatureEvaluator;

final class CorePlugin implements ExtensionPlugin
{
    public function manifest(): PluginManifest
    {
        return new PluginManifest(id: 'tariffler.core', databases: ['pgsql']);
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
