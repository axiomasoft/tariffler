<?php

declare(strict_types=1);

namespace Tariffler\Tests\Consumer;

use Illuminate\Foundation\Application;
use PHPUnit\Framework\Assert;
use Tariffler\Core\Access\DecideAccess;
use Tariffler\Core\Access\ExplainAccess;

final class CoreOnlyApplication
{
    public static function assertConfigured(Application $app): void
    {
        Assert::assertInstanceOf(DecideAccess::class, $app->make(DecideAccess::class));
        Assert::assertInstanceOf(ExplainAccess::class, $app->make(ExplainAccess::class));

        foreach ([
            'Tariffler\\Quotas\\QuotasServiceProvider', 'Tariffler\\Sponsorship\\SponsorshipServiceProvider',
            'Billium\\BilliumServiceProvider', 'Filament\\FilamentServiceProvider',
        ] as $service) {
            Assert::assertFalse($app->bound($service), $service);
            Assert::assertNull($app->getProvider($service), $service);
        }
    }
}
