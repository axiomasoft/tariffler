<?php

declare(strict_types=1);

namespace Tariffler\Core\Database\Seeders;

use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Tariffler\Core\Catalog\BuiltinFeatureEvaluator;
use Tariffler\Core\Catalog\SlotRegistry;
use Tariffler\Core\Data\CanonicalJson;
use Tariffler\Core\Database\CentralConnection;

/**
 * Idempotent seeder registering canonical product-neutral accounting,
 * configuration, and add-on slots in `trf_features`.
 */
final class AccountingSlotsSeeder extends Seeder
{
    public const int DEFINITION_VERSION = 1;

    public const string HANDLER_ID = BuiltinFeatureEvaluator::ID;

    public const string HANDLER_VERSION = BuiltinFeatureEvaluator::VERSION;

    public const string CONFIG_SCHEMA_VERSION = '1';

    /**
     * Build deterministic feature rows for a given space UUID.
     *
     * @return list<array{
     *     space_id: string,
     *     id: string,
     *     feature_key: string,
     *     definition_version: int,
     *     kind: 'boolean'|'metered',
     *     requires_context: bool,
     *     handler_id: string,
     *     handler_version: string,
     *     config_schema_ref: string,
     *     config_schema_version: string
     * }>
     */
    public static function definitionsForSpace(string $spaceId): array
    {
        $spaceId = trim($spaceId);
        if ($spaceId === '') {
            throw new InvalidArgumentException('AccountingSlotsSeeder requires a non-empty space_id.');
        }

        $rows = [];
        foreach (SlotRegistry::all() as $slotKey => $meta) {
            $rows[] = [
                'space_id' => $spaceId,
                'id' => self::deterministicUuid($spaceId, $slotKey, self::DEFINITION_VERSION),
                'feature_key' => $slotKey,
                'definition_version' => self::DEFINITION_VERSION,
                'kind' => $meta['feature_kind'],
                'requires_context' => false,
                'handler_id' => self::HANDLER_ID,
                'handler_version' => self::HANDLER_VERSION,
                'config_schema_ref' => CanonicalJson::encode([
                    'schema' => 'tariffler.slot.v1',
                    'category' => $meta['category'],
                    'aliases' => $meta['aliases'],
                    'requires' => $meta['requires'],
                    'degradation_mode' => $meta['degradation_mode'],
                ]),
                'config_schema_version' => self::CONFIG_SCHEMA_VERSION,
            ];
        }

        return $rows;
    }

    /**
     * Idempotently seed all registered slots into `trf_features` for a space.
     *
     * @return list<string> Canonical slot keys seeded or already present.
     */
    public function seedForSpace(ConnectionInterface $connection, string $spaceId): array
    {
        $rows = self::definitionsForSpace($spaceId);
        $connection->table('trf_features')->insertOrIgnore($rows);

        return array_map(
            static fn (array $row): string => $row['feature_key'],
            $rows,
        );
    }

    /**
     * Execute the seeder against the configured central connection.
     */
    public function run(?string $spaceId = null, ?ConnectionInterface $connection = null): void
    {
        $db = $connection ?? DB::connection(CentralConnection::name());
        if ($spaceId !== null) {
            $this->seedForSpace($db, $spaceId);

            return;
        }

        /** @var list<object{id: string}> $spaces */
        $spaces = $db->table('trf_spaces')->select('id')->get()->all();
        foreach ($spaces as $space) {
            $this->seedForSpace($db, (string) $space->id);
        }
    }

    /**
     * RFC 4122 deterministic v5-style UUID derived from space_id, slot key, and definition version.
     */
    private static function deterministicUuid(string $spaceId, string $slotKey, int $version): string
    {
        $hash = hash('sha256', "tariffler:slot:v{$version}:{$spaceId}:{$slotKey}", true);
        $bytes = substr($hash, 0, 16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0F) | 0x50);
        $bytes[8] = chr((ord($bytes[8]) & 0x3F) | 0x80);
        $hex = bin2hex($bytes);

        return sprintf(
            '%s-%s-%s-%s-%s',
            substr($hex, 0, 8),
            substr($hex, 8, 4),
            substr($hex, 12, 4),
            substr($hex, 16, 4),
            substr($hex, 20, 12),
        );
    }
}
