<?php

declare(strict_types=1);

namespace Tariffler\Tests\Consumer;

use Composer\InstalledVersions;
use Illuminate\Contracts\Container\Container;
use PHPUnit\Framework\Assert;
use Tariffler\Core\Access\DecideAccess;
use Tariffler\Core\Access\ExplainAccess;

final class CoreOnlyApplication
{
    public static function assertInstalled(Container $app): void
    {
        Assert::assertInstanceOf(DecideAccess::class, $app->make(DecideAccess::class));
        Assert::assertInstanceOf(ExplainAccess::class, $app->make(ExplainAccess::class));

        foreach (['axiomasoft/tariffler-quotas', 'axiomasoft/tariffler-sponsorship', 'axiomasoft/billium', 'filament/filament'] as $package) {
            Assert::assertFalse(InstalledVersions::isInstalled($package), $package);
        }
        foreach ([
            'Tariffler\\Quotas\\QuotasServiceProvider', 'Tariffler\\Sponsorship\\SponsorshipServiceProvider',
            'Billium\\BilliumServiceProvider', 'Filament\\FilamentServiceProvider',
        ] as $service) {
            Assert::assertFalse($app->bound($service), $service);
            Assert::assertFalse(class_exists($service), $service);
        }
    }
}
