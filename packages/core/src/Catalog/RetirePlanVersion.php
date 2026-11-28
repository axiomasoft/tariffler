<?php

declare(strict_types=1);

namespace Tariffler\Core\Catalog;

use Illuminate\Database\PostgresConnection;
use Tariffler\Core\Data\AdminProof;
use Tariffler\Core\Data\CatalogResult;
use Tariffler\Core\Enums\PlanVersionState;
use Tariffler\Core\Storage\CatalogStore;

final readonly class RetirePlanVersion
{
    public const string ACTION = 'retire_plan_version';

    public function __construct(private CatalogStore $store) {}

    public function retire(
        string $spaceId,
        string $versionId,
        int $expectedRevision,
        string $operationKey,
        AdminProof $adminProof,
    ): CatalogResult {
        return $this->store->mutate(
            $spaceId, $adminProof, self::ACTION, $versionId, $operationKey, $expectedRevision, [],
            function (PostgresConnection $database, int $epoch, string $recordedAt) use ($spaceId, $versionId, $expectedRevision): string {
                $version = $this->store->version($database, $spaceId, $versionId, lock: true);
                if ($version === null || $version->state !== PlanVersionState::Published->value || $version->draft_revision !== $expectedRevision) {
                    throw new CatalogRejection('stale_revision');
                }

                $database->table('trf_plan_versions')->where('space_id', $spaceId)->where('id', $versionId)->update([
                    'state' => PlanVersionState::Retired->value,
                    'retired_at' => $recordedAt,
                ]);

                return $versionId;
            },
        );
    }
}
