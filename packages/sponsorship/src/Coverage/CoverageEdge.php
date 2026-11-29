<?php

declare(strict_types=1);

namespace Tariffler\Sponsorship\Coverage;

use InvalidArgumentException;
use Tariffler\Core\Data\Ref;

final readonly class CoverageEdge
{
    public string $assignmentId;

    public ?string $serviceContext;

    public function __construct(
        string $assignmentId,
        public Ref $from,
        public Ref $beneficiary,
        public CoverageRelationship $relationship,
        ?string $serviceContext = null,
        public string $featureSelector = '*',
        public int $priority = 0,
        public bool $delegable = false,
        public ?Ref $includedBasis = null,
        public ?Ref $overageBasis = null,
        public ?Ref $payer = null,
    ) {
        if (! Ref::isUuid($assignmentId) || $serviceContext === '' || $featureSelector === ''
            || $priority < -2147483648 || $priority > 2147483647
            || (($overageBasis === null) !== ($payer === null))) {
            throw new InvalidArgumentException('Invalid coverage edge assignment, selector, priority or funding.');
        }
        $this->assignmentId = Ref::normalizeId($assignmentId);
        $this->serviceContext = Ref::normalizeId($serviceContext);
    }

    /** @return array<string, bool|int|string|null> */
    public function fields(): array
    {
        return [
            'sponsor_assignment_id' => $this->assignmentId,
            'from_ref' => $this->from->key(),
            'beneficiary_ref' => $this->beneficiary->key(),
            'service_context' => $this->serviceContext,
            'feature_selector' => $this->featureSelector,
            'mode' => 'delegated',
            'priority' => $this->priority,
            'delegable' => $this->delegable,
            'included_basis_ref' => $this->includedBasis?->key(),
            'overage_basis_ref' => $this->overageBasis?->key(),
            'payer_ref' => $this->payer?->key(),
            'relationship_evidence' => $this->relationship->storageKey(),
        ];
    }
}
