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

final readonly class AssignPlan
{
    public const string ACTION = 'assign_plan';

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
        $valid = CatalogStore::validRange($validFrom, $validUntil);
        if ($serviceContext === '' || $slot === '' || $fundingMode === FundingMode::Delegated
            || (($overageBasis === null) !== ($payer === null))
            || ($fundingMode === FundingMode::None && [$agreement, $agreementRevision, $component, $includedBasis, $overageBasis, $payer]
                !== [null, null, null, null, null, null])) {
            throw new InvalidArgumentException('Invalid direct assignment context, slot or funding.');
        }

        $fields = [
            'subject_ref' => $subject,
            'service_context' => $serviceContext,
            'slot' => $slot,
            'plan_version_id' => $versionId,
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

        return $this->store->mutate(
            $spaceId, $adminProof, self::ACTION, $assignmentKey, $operationKey, $expectedRevision, [...$fields, 'valid' => $valid],
            function (PostgresConnection $database, int $epoch, string $recordedAt) use (
                $spaceId, $assignmentKey, $versionId, $expectedRevision, $fields, $valid,
            ): string {
                $version = $this->store->version($database, $spaceId, $versionId, lock: true);
                if ($version === null || $version->state !== PlanVersionState::Published->value) {
                    throw new CatalogRejection('version_unavailable');
                }

                /** @var string|null $id */
                $id = $database->table('trf_assignments')->where('space_id', $spaceId)->where('assignment_key', $assignmentKey)->value('id');
                if ($id === null) {
                    $id = (string) Str::uuid();
                    $database->table('trf_assignments')->insert(['space_id' => $spaceId, 'id' => $id, 'assignment_key' => $assignmentKey]);
                }

                $this->store->replaceSegments(
                    $database, 'trf_assignment_revisions', $spaceId, $id, $expectedRevision,
                    array_map(static fn ($value) => $value instanceof Ref ? $value->key() : $value, $fields), $valid, $epoch, $recordedAt,
                );

                return $id;
            },
        );
    }
}
