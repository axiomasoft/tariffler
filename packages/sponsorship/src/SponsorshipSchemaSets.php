<?php

declare(strict_types=1);

namespace Tariffler\Sponsorship;

use Packman\Attributes\Internal;
use Packman\Schema\Contracts\Migration\SchemaSetProvider;
use Packman\Schema\Data\Migration\SchemaSet;
use Packman\Schema\Enums\SchemaLifecycle;
use Packman\Schema\Enums\SchemaScope;

#[Internal]
final readonly class SponsorshipSchemaSets implements SchemaSetProvider
{
    /** @return list<SchemaSet> */
    public function sets(): array
    {
        return [
            new SchemaSet(
                package: 'axiomasoft/tariffler-sponsorship',
                name: 'central',
                scope: SchemaScope::Central,
                path: dirname(__DIR__).'/database/migrations',
                version: 1,
                drivers: ['pgsql'],
                lifecycle: SchemaLifecycle::Platform,
                requires: ['axiomasoft/tariffler'],
                prerequisiteSets: ['axiomasoft/tariffler:central'],
            ),
        ];
    }
}
