<?php

declare(strict_types=1);

namespace Tariffler\Core\Catalog;

use DateTimeImmutable;
use Illuminate\Database\PostgresConnection;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Tariffler\Core\Data\AdminProof;
use Tariffler\Core\Data\CatalogResult;
use Tariffler\Core\Data\Ref;
use Tariffler\Core\Enums\FundingMode;
use Tariffler\Core\Enums\PlanVersionState;
use Tariffler\Core\Storage\CatalogStore;
use Tariffler\Core\Storage\RefKey;

final readonly class AssignPlan
{
    public const string ACTION = 'assign_plan';

    public const string REVOKE_ACTION = 'revoke_plan_assignment';

    public function __construct(private CatalogStore $store) {}

    public function assign(
        string $spaceId,
        string $assignmentKey,
        string $versionId,
        Ref $subject,
        DateTimeImmutable $validFrom,
        ?DateTimeImmutable $validUntil,
        int $expectedRevision,
        string $operationKey,
        AdminProof $adminProof,
        Ref $evidenceRef,
        ?string $serviceContext = null,
        string $slot = 'default',
        int $priority = 0,
        FundingMode $fundingMode = FundingMode::None,
        ?Ref $agreement = null,
        ?string $agreementRevision = null,
        ?Ref $component = null,
        ?Ref $includedBasis = null,
        ?Ref $overageBasis = null,
        ?Ref $payer = null,
    ): CatalogResult {
        $input = self::input(
            $versionId, $subject, $validFrom, $validUntil, $evidenceRef, $serviceContext, $slot, $priority,
            $fundingMode, $agreement, $agreementRevision, $component, $includedBasis, $overageBasis, $payer,
        );
        // Retain the supplied spelling for E1.2 digest verification on replay.
        $commandInput = array_replace($input, ['service_context' => $serviceContext, 'plan_version_id' => $versionId]);

        return $this->store->mutate(
            $spaceId, $adminProof, self::ACTION, $assignmentKey, $operationKey, $expectedRevision, $commandInput,
            function (PostgresConnection $database, int $epoch, string $recordedAt) use (
                $spaceId, $assignmentKey, $versionId, $expectedRevision, $input,
            ): string {
                $version = $this->store->version($database, $spaceId, $versionId, lock: true);
                if ($version === null || $version->state !== PlanVersionState::Published->value) {
                    throw new CatalogRejection('version_unavailable');
                }

                $assignmentKey = Ref::normalizeId($assignmentKey);
                $id = $this->assignmentId($database, $spaceId, $assignmentKey);
                if ($id === null) {
                    $id = (string) Str::uuid();
                    $database->table('trf_assignments')->insert(['space_id' => $spaceId, 'id' => $id, 'assignment_key' => $assignmentKey]);
                }

                $valid = $input['valid'];
                unset($input['valid']);
                $this->store->replaceSegments(
                    $database, 'trf_assignment_revisions', $spaceId, $id, $expectedRevision,
                    array_map(static fn ($value) => $value instanceof Ref ? $value->key() : $value, $input), $valid, $epoch, $recordedAt,
                );

                return $id;
            },
        );
    }

    public function revoke(
        string $spaceId,
        string $assignmentKey,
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
            $spaceId, $adminProof, self::REVOKE_ACTION, $assignmentKey, $operationKey, $expectedRevision, $input,
            function (PostgresConnection $database, int $epoch, string $recordedAt) use (
                $spaceId, $assignmentKey, $expectedRevision, $input, $adminProof,
            ): array {
                $id = $this->assignmentId($database, $spaceId, Ref::normalizeId($assignmentKey));
                if ($id === null) {
                    throw new CatalogRejection('assignment_unavailable');
                }

                return $this->store->revokeSegments(
                    $database, 'trf_assignment_revisions', $spaceId, $id, $expectedRevision, $input, $adminProof->actor, $epoch, $recordedAt,
                );
            },
        );
    }

    /** @return array{valid: string, reason: string, evidence_ref: Ref} */
    public static function revocationInput(DateTimeImmutable $from, ?DateTimeImmutable $until, string $reason, Ref $evidence): array
    {
        return CatalogStore::revocationInput($from, $until, $reason, $evidence);
    }

    private function assignmentId(PostgresConnection $database, string $spaceId, string $assignmentKey): ?string
    {
        $query = $database->table('trf_assignments')->useWritePdo()->where('space_id', $spaceId);
        /** @var list<string> $matches */
        $matches = RefKey::whereId($query, 'assignment_key', $assignmentKey)->limit(2)->pluck('id')->values()->all();
        if (count($matches) > 1) {
            throw new CatalogRejection('ambiguous_assignment_key');
        }

        return $matches[0] ?? null;
    }

    /**
     * Build the assignment input to authorize and pass to AdminProof::digest().
     *
     * @return array{valid: string, subject_ref: Ref, service_context: ?string, slot: string, plan_version_id: string,
     *     priority: int, funding_mode: string, agreement_ref: ?Ref, agreement_revision: ?string, component_ref: ?Ref,
     *     included_basis_ref: ?Ref, overage_basis_ref: ?Ref, payer_ref: ?Ref, evidence_ref: Ref}
     */
    public static function input(
        string $versionId,
        Ref $subject,
        DateTimeImmutable $validFrom,
        ?DateTimeImmutable $validUntil,
        Ref $evidenceRef,
        ?string $serviceContext = null,
        string $slot = 'default',
        int $priority = 0,
        FundingMode $fundingMode = FundingMode::None,
        ?Ref $agreement = null,
        ?string $agreementRevision = null,
        ?Ref $component = null,
        ?Ref $includedBasis = null,
        ?Ref $overageBasis = null,
        ?Ref $payer = null,
    ): array {
        $valid = CatalogStore::validRange($validFrom, $validUntil);
        if ($serviceContext === '' || $slot === '' || $fundingMode === FundingMode::Delegated
            || (($overageBasis === null) !== ($payer === null))
            || ($fundingMode === FundingMode::None && [$agreement, $agreementRevision, $component, $includedBasis, $overageBasis, $payer]
                !== [null, null, null, null, null, null])) {
            throw new InvalidArgumentException('Invalid direct assignment context, slot or funding.');
        }

        return [
            'valid' => $valid,
            'subject_ref' => $subject,
            'service_context' => Ref::normalizeId($serviceContext),
            'slot' => $slot,
            'plan_version_id' => Ref::normalizeId($versionId),
            'priority' => $priority,
            'funding_mode' => $fundingMode->value,
            'agreement_ref' => $agreement,
            'agreement_revision' => $agreementRevision,
            'component_ref' => $component,
            'included_basis_ref' => $includedBasis,
            'overage_basis_ref' => $overageBasis,
            'payer_ref' => $payer,
            'evidence_ref' => $evidenceRef,
        ];
    }
}
