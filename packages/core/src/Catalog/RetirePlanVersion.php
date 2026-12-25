<?php

declare(strict_types=1);

namespace Tariffler\Core\Catalog;

use Illuminate\Database\PostgresConnection;
use InvalidArgumentException;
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
                $plan = self::planPure(
                    $spaceId,
                    $version->id ?? $versionId,
                    $version?->state,
                    $version?->draft_revision,
                    $expectedRevision,
                    $recordedAt,
                );

                $database->table('trf_plan_versions')
                    ->where('space_id', $spaceId)
                    ->where('id', $plan['version_id'])
                    ->update($plan['version_update']);

                return $plan['version_id'];
            },
        );
    }

    /**
     * Pure calculation of the retirement write plan from a locked version snapshot.
     * Accesses no database connection, system clock, container, or mutable global state.
     *
     * @return array{
     *     version_id: string,
     *     version_update: array{
     *         state: string,
     *         retired_at: string,
     *     },
     *     command_result: array{
     *         result_ref: string,
     *         state: string,
     *         retired_at: string,
     *     },
     * }
     */
    public static function planPure(
        string $spaceId,
        string $versionId,
        ?string $versionState,
        ?int $draftRevision,
        int $expectedRevision,
        string $retiredAt,
    ): array {
        if ($versionState !== PlanVersionState::Published->value || $draftRevision !== $expectedRevision) {
            throw new CatalogRejection('stale_revision');
        }
        if (trim($spaceId) === '' || trim($versionId) === '' || $expectedRevision < 0 || trim($retiredAt) === '') {
            throw new InvalidArgumentException('Retirement plan requires space, version, nonnegative expected revision and recorded timestamp.');
        }

        return [
            'version_id' => $versionId,
            'version_update' => [
                'state' => PlanVersionState::Retired->value,
                'retired_at' => $retiredAt,
            ],
            'command_result' => [
                'result_ref' => $versionId,
                'state' => PlanVersionState::Retired->value,
                'retired_at' => $retiredAt,
            ],
        ];
    }
}
