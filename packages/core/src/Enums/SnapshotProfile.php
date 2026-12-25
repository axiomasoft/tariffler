<?php

declare(strict_types=1);

namespace Tariffler\Core\Enums;

/**
 * Explicit wire format profiles defined by Paritone S03a (`entitlement-snapshot-profiles.v1`).
 */
enum SnapshotProfile: string
{
    case ParitoneClosedV1 = 'paritone_closed_v1';

    case TarifflerPhpExtendedV1 = 'tariffler_php_extended_v1';
}
