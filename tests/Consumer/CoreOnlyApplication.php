<?php

declare(strict_types=1);

namespace Tariffler\Tests\Consumer;

use Illuminate\Foundation\Application;
use Packman\Plugins\Contracts\Contributions\Extensions;
use PHPUnit\Framework\Assert;
use Tariffler\Core\Access\DecideAccess;
use Tariffler\Core\Access\ExplainAccess;
use Tariffler\Core\Contracts\CoverageContributor;

final class CoreOnlyApplication
{
    public static function assertConfigured(Application $app): void
    {
        Assert::assertInstanceOf(DecideAccess::class, $app->make(DecideAccess::class));
        Assert::assertInstanceOf(ExplainAccess::class, $app->make(ExplainAccess::class));
        Assert::assertSame([], $app->make(Extensions::class)->resolve(CoverageContributor::class));

        foreach ([
            'Tariffler\\Quotas\\QuotasServiceProvider',
            'Billium\\BilliumServiceProvider', 'Filament\\FilamentServiceProvider',
        ] as $service) {
            Assert::assertFalse($app->bound($service), $service);
            Assert::assertNull($app->getProvider($service), $service);
        }
    }
}
