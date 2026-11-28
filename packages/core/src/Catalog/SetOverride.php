<?php

declare(strict_types=1);

namespace Tariffler\Core\Catalog;

use DateTimeImmutable;
use Illuminate\Database\PostgresConnection;
use InvalidArgumentException;
use Tariffler\Core\Data\AdminProof;
use Tariffler\Core\Data\CanonicalJson;
use Tariffler\Core\Data\CatalogResult;
use Tariffler\Core\Data\PlanTermView;
use Tariffler\Core\Data\Ref;
use Tariffler\Core\Enums\FeatureKind;
use Tariffler\Core\Enums\OverrideAction;
use Tariffler\Core\Enums\RuleState;
use Tariffler\Core\Storage\CatalogStore;

final readonly class SetOverride
{
    public const string ACTION = 'set_override';

    public function __construct(private CatalogStore $store) {}

    /** @param array{rule_state?: string, limit_minor?: ?string}|null $value */
    public function override(
        string $spaceId,
        string $overrideKey,
        Ref $target,
        string $featureId,
        OverrideAction $action,
        DateTimeImmutable $validFrom,
        ?DateTimeImmutable $validUntil,
        int $expectedRevision,
        string $operationKey,
        AdminProof $adminProof,
        Ref $authorityRef,
        Ref $evidenceRef,
        ?string $serviceContext = null,
        ?string $assignmentId = null,
        ?array $value = null,
        int $priority = 0,
    ): CatalogResult {
        $valid = CatalogStore::validRange($validFrom, $validUntil);
        if ($serviceContext === '' || ($action === OverrideAction::LocalBlock ? $value !== null : $assignmentId === null)) {
            throw new InvalidArgumentException('Invalid override context, assignment or value.');
        }
        $rule = match ($action) {
            OverrideAction::LocalBlock => null,
            OverrideAction::NarrowLimit => BuiltinFeatureEvaluator::overrideRule($value, RuleState::Limited),
            OverrideAction::ReplaceRule => BuiltinFeatureEvaluator::overrideRule($value),
        };
        $ruleValue = $rule === null ? null : ['rule_state' => $rule->ruleState->value, 'limit_minor' => $rule->limitMinor];
        $fields = [
            'target_ref' => $target,
            'service_context' => $serviceContext,
            'feature_id' => $featureId,
            'priority' => $priority,
            'assignment_id' => $assignmentId,
            'action' => $action->value,
            'authority_ref' => $authorityRef,
            'evidence_ref' => $evidenceRef,
        ];

        return $this->store->mutate(
            $spaceId, $adminProof, self::ACTION, $overrideKey, $operationKey, $expectedRevision,
            [...$fields, 'value' => $ruleValue, 'valid' => $valid],
            function (PostgresConnection $database, int $epoch, string $recordedAt) use (
                $spaceId, $overrideKey, $featureId, $assignmentId, $expectedRevision, $fields, $valid, $rule, $ruleValue,
            ): string {
                /** @var string|null $kind */
                $kind = $database->table('trf_features')->where('space_id', $spaceId)->where('id', $featureId)
                    ->sharedLock()->value('kind');
                if ($kind === null) {
                    throw new CatalogRejection('feature_unavailable');
                }
                if ($assignmentId !== null && ! $database->table('trf_assignments')
                    ->where('space_id', $spaceId)->where('id', $assignmentId)->exists()) {
                    throw new CatalogRejection('assignment_unavailable');
                }
                if ($rule !== null) {
                    PlanTermView::validateKind(FeatureKind::from($kind), $rule->ruleState);
                }

                return $this->store->replaceSegments(
                    $database, 'trf_overrides', $spaceId, $overrideKey, $expectedRevision, [
                        ...array_map(static fn ($value) => $value instanceof Ref ? $value->key() : $value, $fields),
                        'value' => $ruleValue === null ? null : CanonicalJson::encode($ruleValue),
                    ], $valid, $epoch, $recordedAt,
                );
            },
        );
    }
}
