<?php

declare(strict_types=1);

namespace Tariffler\Quotas\Data;

use Tariffler\Core\Data\CommandReceipt;
use Tariffler\Core\Data\Ref;

final readonly class AllocationResult
{
    public ?string $revisionId;

    public ?string $digest;

    public ?string $factId;

    public ?string $snapshotId;

    public ?string $unresolvedAllocationId;

    public ?Ref $originalBasis;

    public ?string $periodRef;

    /** @var array<string, mixed>|null */
    public ?array $commercialMapping;

    public ?string $included;

    public ?string $billable;

    public ?string $unresolved;

    public ?string $billable_delta;

    public ?string $export_quantity;

    public int $new_billable_lines;

    public ?Ref $payer;

    public ?string $reason;

    public bool $replayed;

    public function __construct(public CommandReceipt $command)
    {
        /** @var array{digest?: string, included?: string, billable?: string, unresolved?: string, billable_delta?: string,
         *     export_quantity?: ?string, new_billable_lines?: int, payer_ref?: ?string, reason?: ?string, fact_replay?: bool,
         *     fact_id?: string, snapshot_id?: string, unresolved_allocation_id?: ?string, original_basis_ref?: string,
         *     period_ref?: string, commercial_mapping?: array<string, mixed>|null} $body
         */
        $body = $command->resultBody;
        $this->revisionId = $command->resultRef;
        $this->digest = $body['digest'] ?? null;
        $this->factId = $body['fact_id'] ?? null;
        $this->snapshotId = $body['snapshot_id'] ?? null;
        $this->unresolvedAllocationId = $body['unresolved_allocation_id'] ?? null;
        $this->originalBasis = Ref::fromKey($body['original_basis_ref'] ?? null);
        $this->periodRef = $body['period_ref'] ?? null;
        $this->commercialMapping = $body['commercial_mapping'] ?? null;
        $this->included = $body['included'] ?? null;
        $this->billable = $body['billable'] ?? null;
        $this->unresolved = $body['unresolved'] ?? null;
        $this->billable_delta = $body['billable_delta'] ?? null;
        $this->export_quantity = $body['export_quantity'] ?? null;
        $this->new_billable_lines = $body['new_billable_lines'] ?? 0;
        $this->payer = Ref::fromKey($body['payer_ref'] ?? null);
        $this->reason = $body['reason'] ?? null;
        $this->replayed = $command->replayed || ($body['fact_replay'] ?? false);
    }
}
