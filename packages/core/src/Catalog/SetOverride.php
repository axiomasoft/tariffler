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

    public const string REVOKE_ACTION = 'revoke_override';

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
        $input = self::input(
            $target, $featureId, $action, $validFrom, $validUntil, $authorityRef, $evidenceRef,
            $serviceContext, $assignmentId, $value, $priority,
        );
        // Retain the supplied spelling for E1.2 digest verification on replay.
        $commandInput = array_replace($input, [
            'service_context' => $serviceContext, 'feature_id' => $featureId, 'assignment_id' => $assignmentId,
        ]);

        return $this->store->mutate(
            $spaceId, $adminProof, self::ACTION, $overrideKey, $operationKey, $expectedRevision, $commandInput,
            function (PostgresConnection $database, int $epoch, string $recordedAt) use (
                $spaceId, $overrideKey, $featureId, $assignmentId, $expectedRevision, $input,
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

                $rule = $input['value'];
                if ($rule !== null) {
                    PlanTermView::validateKind(FeatureKind::from($kind), RuleState::from($rule['rule_state']));
                }

                $valid = $input['valid'];
                unset($input['valid']);
                $input['value'] = $rule === null ? null : CanonicalJson::encode($rule);

                return $this->store->replaceSegments(
                    $database, 'trf_overrides', $spaceId, Ref::normalizeId($overrideKey), $expectedRevision,
                    array_map(static fn ($value) => $value instanceof Ref ? $value->key() : $value, $input), $valid, $epoch, $recordedAt,
                );
            },
        );
    }

    public function revoke(
        string $spaceId,
        string $overrideKey,
        DateTimeImmutable $validFrom,
        ?DateTimeImmutable $validUntil,
        int $expectedRevision,
        string $operationKey,
        AdminProof $adminProof,
        string $reason,
        Ref $evidenceRef,
    ): CatalogResult {
        $input = self::revocationInput($validFrom, $validUntil, $reason, $evidenceRef);

        return $this->store->mutate(
            $spaceId, $adminProof, self::REVOKE_ACTION, $overrideKey, $operationKey, $expectedRevision, $input,
            fn (PostgresConnection $database, int $epoch, string $recordedAt): array => $this->store->revokeSegments(
                $database, 'trf_overrides', $spaceId, Ref::normalizeId($overrideKey), $expectedRevision, $input, $adminProof->actor, $epoch, $recordedAt,
            ),
        );
    }

    /** @return array{valid: string, reason: string, evidence_ref: Ref} */
    public static function revocationInput(DateTimeImmutable $from, ?DateTimeImmutable $until, string $reason, Ref $evidence): array
    {
        return CatalogStore::revocationInput($from, $until, $reason, $evidence);
    }

    /**
     * Build the override input to authorize and pass to AdminProof::digest().
     *
     * @param  array{rule_state?: string, limit_minor?: ?string}|null  $value
     * @return array{valid: string, value: ?array{rule_state: string, limit_minor: ?string}, target_ref: Ref,
     *     service_context: ?string, feature_id: string, priority: int, assignment_id: ?string,
     *     action: string, authority_ref: Ref, evidence_ref: Ref}
     */
    public static function input(
        Ref $target,
        string $featureId,
        OverrideAction $action,
        DateTimeImmutable $validFrom,
        ?DateTimeImmutable $validUntil,
        Ref $authorityRef,
        Ref $evidenceRef,
        ?string $serviceContext = null,
        ?string $assignmentId = null,
        ?array $value = null,
        int $priority = 0,
    ): array {
        $valid = CatalogStore::validRange($validFrom, $validUntil);
        if ($serviceContext === '' || ($action === OverrideAction::LocalBlock ? $value !== null : $assignmentId === null)) {
            throw new InvalidArgumentException('Invalid override context, assignment or value.');
        }
        $rule = match ($action) {
            OverrideAction::LocalBlock => null,
            OverrideAction::NarrowLimit => BuiltinFeatureEvaluator::overrideRule($value, RuleState::Limited),
            OverrideAction::ReplaceRule => BuiltinFeatureEvaluator::overrideRule($value),
        };

        return [
            'valid' => $valid,
            'value' => $rule === null ? null : ['rule_state' => $rule->ruleState->value, 'limit_minor' => $rule->limitMinor],
            'target_ref' => $target,
            'service_context' => Ref::normalizeId($serviceContext),
            'feature_id' => Ref::normalizeId($featureId),
            'priority' => $priority,
            'assignment_id' => Ref::normalizeId($assignmentId),
            'action' => $action->value,
            'authority_ref' => $authorityRef,
            'evidence_ref' => $evidenceRef,
        ];
    }
}
