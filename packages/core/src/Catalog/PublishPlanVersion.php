<?php

declare(strict_types=1);

namespace Tariffler\Core\Catalog;

use Illuminate\Database\PostgresConnection;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Tariffler\Core\Data\AdminProof;
use Tariffler\Core\Data\CatalogResult;
use Tariffler\Core\Data\PlanTermView;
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
        return $this->store->mutate(
            $spaceId, $adminProof, self::ACTION, $versionId, $operationKey, $expectedRevision,
            fn (PostgresConnection $database, bool $lock): ?array => $this->proofInput($database, $spaceId, $versionId, $lock),
            function (PostgresConnection $database, int $epoch, string $recordedAt) use (
                $spaceId, $versionId, $expectedRevision, $adminProof,
            ): string {
                $version = $this->store->version($database, $spaceId, $versionId, lock: true);
                if ($version === null || $version->state !== PlanVersionState::Draft->value || $version->draft_revision !== $expectedRevision) {
                    throw new CatalogRejection('stale_revision');
                }

                $versionId = $version->id;
                $compiled = $this->compiler->compile($database, $spaceId, $versionId, $version->base_version_id);
                $plan = self::planPure(
                    $spaceId,
                    $versionId,
                    $version->state,
                    $version->draft_revision,
                    $expectedRevision,
                    $compiled['terms'],
                    $compiled['digest'],
                    $recordedAt,
                    $adminProof->actor->key(),
                    static fn (): string => (string) Str::uuid(),
                );
                $this->store->insertTerms($database, $plan['inherited_terms']);
                $database->table('trf_plan_versions')
                    ->where('space_id', $spaceId)
                    ->where('id', $plan['version_id'])
                    ->update($plan['version_update']);

                return $plan['version_id'];
            },
        );
    }

    /**
     * Pure calculation of the publication write plan from an already-compiled term set.
     * Accesses no database connection, system clock, container, or mutable global state.
     *
     * @param  array<array-key, array{term: PlanTermView, paramsJson: ?string}>  $compiledTerms
     * @param  callable(): string  $nextId
     * @return array{
     *     version_id: string,
     *     inherited_terms: list<array<string, int|string|null>>,
     *     version_update: array{
     *         state: string,
     *         terms_digest: string,
     *         published_at: string,
     *         published_by: string,
     *     },
     *     command_result: array{
     *         result_ref: string,
     *         terms_digest: string,
     *         inherited_count: int,
     *     },
     * }
     */
    public static function planPure(
        string $spaceId,
        string $versionId,
        string $versionState,
        int $draftRevision,
        int $expectedRevision,
        array $compiledTerms,
        string $termsDigest,
        string $publishedAt,
        string $publishedBy,
        callable $nextId,
    ): array {
        if ($versionState !== PlanVersionState::Draft->value || $draftRevision !== $expectedRevision) {
            throw new CatalogRejection('stale_revision');
        }
        if (preg_match('/\A[0-9a-f]{64}\z/', $termsDigest) !== 1) {
            throw new InvalidArgumentException('Publication terms digest must be a lowercase SHA-256 hex string.');
        }
        if (trim($publishedAt) === '' || trim($publishedBy) === '') {
            throw new InvalidArgumentException('Publication requires recorded timestamp and actor key.');
        }

        $ordered = array_values($compiledTerms);
        usort(
            $ordered,
            static fn (array $left, array $right): int => $left['term']->featureKey <=> $right['term']->featureKey,
        );

        $inherited = [];
        foreach ($ordered as ['term' => $term, 'paramsJson' => $paramsJson]) {
            if ($term->originVersionId === $versionId) {
                continue;
            }
            $inherited[] = [
                'space_id' => $spaceId,
                'id' => $nextId(),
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

        return [
            'version_id' => $versionId,
            'inherited_terms' => $inherited,
            'version_update' => [
                'state' => PlanVersionState::Published->value,
                'terms_digest' => $termsDigest,
                'published_at' => $publishedAt,
                'published_by' => $publishedBy,
            ],
            'command_result' => [
                'result_ref' => $versionId,
                'terms_digest' => $termsDigest,
                'inherited_count' => count($inherited),
            ],
        ];
    }

    /**
     * Capture with the draft being approved, then pass to AdminProof::digest().
     *
     * @return array{draft_token: string}
     */
    public function input(string $spaceId, string $versionId): array
    {
        return $this->proofInput($this->store->connection(), $spaceId, $versionId, lock: false)
            ?? throw new CatalogRejection('stale_revision');
    }

    /** @return array{draft_token: string}|null */
    private function proofInput(PostgresConnection $database, string $spaceId, string $versionId, bool $lock): ?array
    {
        $version = $this->store->version($database, $spaceId, $versionId, $lock);

        return $version === null ? null : ['draft_token' => $version->draft_token];
    }
}
