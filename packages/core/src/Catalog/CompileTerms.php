<?php

declare(strict_types=1);

namespace Tariffler\Core\Catalog;

use Illuminate\Database\PostgresConnection;
use InvalidArgumentException;
use stdClass;
use Tariffler\Core\Contracts\FeatureEvaluator;
use Tariffler\Core\Data\CanonicalJson;
use Tariffler\Core\Data\PlanTermView;
use Tariffler\Core\Enums\PlanVersionState;
use Tariffler\Core\Storage\CatalogStore;
use Tariffler\Core\Storage\HandlerRegistry;

final readonly class CompileTerms
{
    public function __construct(private CatalogStore $store, private HandlerRegistry $handlers) {}

    /**
     * @internal
     *
     * @return array{terms: array<array-key, array{term: PlanTermView, paramsJson: ?string}>, digest: string}
     */
    public function compile(PostgresConnection $database, string $spaceId, string $versionId, ?string $baseId): array
    {
        $seen = [$versionId => true];
        for ($ancestorId = $baseId; $ancestorId !== null; $ancestorId = $ancestor->base_version_id) {
            if (isset($seen[$ancestorId])) {
                throw new CatalogRejection('inheritance_cycle');
            }
            $seen[$ancestorId] = true;
            $ancestor = $this->store->version($database, $spaceId, $ancestorId);
            if ($ancestor === null || $ancestor->state === PlanVersionState::Draft->value
                || ($ancestorId === $baseId && $ancestor->state !== PlanVersionState::Published->value)) {
                throw new CatalogRejection('base_version_unavailable');
            }
        }

        // A published base already contains its complete partition of terms.
        $rows = [];
        if ($baseId !== null) {
            foreach ($this->store->termRows($database, $spaceId, $baseId) as $row) {
                $rows[$row->feature_key] = $row;
            }
        }
        foreach ($this->store->termRows($database, $spaceId, $versionId) as $row) {
            if ($row->origin_version_id !== $versionId) {
                throw new CatalogRejection('invalid_draft_term_origin');
            }
            $rows[$row->feature_key] = $row;
        }

        $terms = [];
        $digest = new stdClass;
        foreach ($rows as $row) {
            $term = $this->store->termView($row);
            PlanTermView::validateKind($term->kind, $term->ruleState);
            if ($term->schemaVersion !== $row->config_schema_version
                || ($row->params_json !== null && $row->schema_version === null)) {
                throw new InvalidArgumentException('Term schema version does not match the feature definition.');
            }

            $handler = $this->handlers->resolve(FeatureEvaluator::class, $term->handlerId, $term->handlerVersion);
            if ($handler->id() !== $term->handlerId || $handler->version() !== $term->handlerVersion) {
                throw new InvalidArgumentException('Evaluator identity does not match the registered handler key.');
            }
            // termView checked the stored JSON. Decode a separate object graph for the evaluator.
            /** @var array<string, mixed> $validationParams */
            $validationParams = $row->params_json === null ? [] : (array) json_decode($row->params_json, flags: JSON_THROW_ON_ERROR);
            $handler->validate($validationParams, $term->schemaVersion);

            $terms[$term->featureKey] = ['term' => $term, 'paramsJson' => $row->params_json];
            $digest->{$term->featureKey} = [
                'definition_version' => $term->definitionVersion,
                'kind' => $term->kind->value,
                'rule_state' => $term->ruleState->value,
                'limit_minor' => $term->limitMinor,
                'override_policy' => $term->overridePolicy->value,
                'origin_version_id' => $term->originVersionId,
                'handler_id' => $term->handlerId,
                'handler_version' => $term->handlerVersion,
                'schema_version' => $term->schemaVersion,
                'params' => (object) $term->params,
                'meter_policy_ref' => $term->meterPolicyRef,
            ];
        }

        return ['terms' => $terms, 'digest' => CanonicalJson::digest(['digest_version' => 1, 'terms' => $digest])];
    }
}
