<?php

declare(strict_types=1);

namespace Tariffler\Core\Catalog;

use Illuminate\Database\PostgresConnection;
use Illuminate\Support\Str;
use Tariffler\Core\Data\AdminProof;
use Tariffler\Core\Data\CatalogResult;
use Tariffler\Core\Data\Ref;
use Tariffler\Core\Enums\PlanVersionState;
use Tariffler\Core\Storage\CatalogStore;

final readonly class PublishPlanVersion
{
    public const string ACTION = 'publish_plan_version';

    public function __construct(private CatalogStore $store, private CompileTerms $compiler) {}

    public function publish(
        string $spaceId,
        string $versionId,
        int $expectedRevision,
        string $operationKey,
        AdminProof $adminProof,
    ): CatalogResult {
        $versionId = Ref::normalizeId($versionId);

        return $this->store->mutate(
            $spaceId, $adminProof, self::ACTION, $versionId, $operationKey, $expectedRevision,
            fn (PostgresConnection $database, bool $lock): array => $this->proofInput($database, $spaceId, $versionId, $lock),
            function (PostgresConnection $database, int $epoch, string $recordedAt) use (
                $spaceId, $versionId, $expectedRevision, $adminProof,
            ): string {
                $version = $this->store->version($database, $spaceId, $versionId, lock: true);
                if ($version === null || $version->state !== PlanVersionState::Draft->value || $version->draft_revision !== $expectedRevision) {
                    throw new CatalogRejection('stale_revision');
                }

                $versionId = $version->id;
                $compiled = $this->compiler->compile($database, $spaceId, $versionId, $version->base_version_id);
                $inherited = [];
                foreach ($compiled['terms'] as ['term' => $term, 'paramsJson' => $paramsJson]) {
                    if ($term->originVersionId === $versionId) {
                        continue;
                    }
                    $inherited[] = [
                        'space_id' => $spaceId,
                        'id' => (string) Str::uuid(),
                        'version_id' => $versionId,
                        'feature_id' => $term->featureId,
                        'feature_key' => $term->featureKey,
                        'rule_state' => $term->ruleState->value,
                        'limit_minor' => $term->limitMinor,
                        'meter_policy_ref' => $term->meterPolicyRef?->key(),
                        // Keep the stored numeric types that the evaluator validated.
                        'params_json' => $paramsJson,
                        'schema_version' => $term->schemaVersion,
                        'override_policy' => $term->overridePolicy->value,
                        'origin_version_id' => $term->originVersionId,
                    ];
                }
                $this->store->insertTerms($database, $inherited);
                $database->table('trf_plan_versions')->where('space_id', $spaceId)->where('id', $versionId)->update([
                    'state' => PlanVersionState::Published->value,
                    'terms_digest' => $compiled['digest'],
                    'published_at' => $recordedAt,
                    'published_by' => $adminProof->actor->key(),
                ]);

                return $versionId;
            },
        );
    }

    /**
     * Capture with the draft being approved, then pass to AdminProof::digest().
     *
     * @return array{draft_token: string}
     */
    public function input(string $spaceId, string $versionId): array
    {
        return $this->proofInput($this->store->connection(), $spaceId, $versionId, lock: false);
    }

    /** @return array{draft_token: string} */
    private function proofInput(PostgresConnection $database, string $spaceId, string $versionId, bool $lock): array
    {
        $version = $this->store->version($database, $spaceId, $versionId, $lock);
        if ($version === null) {
            throw new CatalogRejection('stale_revision');
        }

        return ['draft_token' => $version->draft_token];
    }
}
