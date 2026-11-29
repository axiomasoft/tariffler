<?php

declare(strict_types=1);

namespace TarifflerExample\DurationMeter;

use LogicException;
use Packman\Plugins\Contracts\Contributions\Extensions;
use Tariffler\Core\Data\CanonicalJson;
use Tariffler\Core\Database\CentralConnection;
use Tariffler\Quotas\Contracts\MeterDefinition;

final readonly class SnapshotMeter
{
    public function __construct(private Extensions $extensions) {}

    /** @return array{handler: MeterDefinition, format: int, digest: string, basis: string} */
    public function forSnapshot(string $space, string $id): array
    {
        $row = CentralConnection::database(direct: true)->table('trf_decision_snapshots')
            ->where('space_id', $space)->where('id', $id)->sole();
        $snapshot = CanonicalJson::decodeStoredObject($row->body);
        if ($row->format_version !== 1 || $snapshot->format_version !== 1
            || ! hash_equals($row->digest, hash('sha256', CanonicalJson::encodeStoredObject($snapshot)))
            || ($snapshot->meter->handler_id ?? null) !== 'meter'
            || ! is_string($snapshot->meter->handler_version ?? null)) {
            throw new LogicException('Unsupported or invalid duration meter snapshot.');
        }
        $handler = $this->extensions->handler(MeterDefinition::class, 'meter@'.$snapshot->meter->handler_version);
        if (! $handler instanceof MeterDefinition) {
            throw new LogicException('Invalid duration meter handler.');
        }

        return ['handler' => $handler, 'format' => $row->format_version, 'digest' => $row->digest, 'basis' => $row->original_basis_ref];
    }

    /** Run while writers are paused for the deployment, across the central store's spaces. */
    public static function assertCanRetireV1(): void
    {
        // Retained snapshots can still be corrected. Live reservations also pin their snapshot.
        $references = CentralConnection::database(direct: true)->table('trf_decision_snapshots')
            ->where('body->meter->handler_id', 'meter')->where('body->meter->handler_version', '1');
        if ($references->exists()) {
            throw new LogicException('Cannot retire meter@1 while its snapshots are retained.');
        }
    }
}
