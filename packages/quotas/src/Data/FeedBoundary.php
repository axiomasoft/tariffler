<?php

declare(strict_types=1);

namespace Tariffler\Quotas\Data;

use InvalidArgumentException;
use Tariffler\Core\Storage\CatalogStore;
use Tariffler\Quotas\Contracts\BillableFeedV2;
use Tariffler\Quotas\Contracts\FeedAccessDenied;
use Tariffler\Quotas\Funding\MinorUnits;

/**
 * Consistent read boundary captured from trf_stream_windows and trf_outbox_sequences.
 * Bound to the caller's FeedScope digest so a boundary cannot be replayed across recipients or spaces.
 */
final readonly class FeedBoundary
{
    /** @var numeric-string */
    public string $outThrough;

    public function __construct(
        public BillableWindow $window,
        public string $scopeDigest,
        string $outThrough,
        public int $generation,
        public string $windowStatus,
        public string $contractVersion = BillableFeedV2::SCHEMA,
    ) {
        if (preg_match('/^[0-9a-f]{64}$/D', $scopeDigest) !== 1) {
            throw new InvalidArgumentException('A feed boundary requires a SHA-256 scopeDigest.');
        }
        $this->outThrough = MinorUnits::validate($outThrough);
        if ($generation < 0) {
            throw new InvalidArgumentException('A feed boundary generation cannot be negative.');
        }
        if ($windowStatus !== 'open' && $windowStatus !== 'sealed') {
            throw new InvalidArgumentException('A feed boundary status must be open or sealed.');
        }
        if ($contractVersion !== BillableFeedV2::SCHEMA) {
            throw new InvalidArgumentException('Unsupported BillableFeedV2 contract version.');
        }
    }

    public function assertScope(FeedScope $scope): void
    {
        if (! hash_equals($this->scopeDigest, $scope->digest())) {
            throw new FeedAccessDenied('scope_mismatch');
        }
        $scope->assertMatchesWindow($this->window);
    }

    /**
     * @return array{
     *     contract_version: string,
     *     scope_digest: string,
     *     space_id: string,
     *     window_id: string,
     *     export_partition: string,
     *     period_ref: string,
     *     starts_at: string,
     *     ends_at: string,
     *     seller_ref: ?string,
     *     environment: ?string,
     *     billium_source_ref: ?string,
     *     status: string,
     *     generation: int,
     *     out_through: numeric-string
     * }
     */
    public function toArray(): array
    {
        return [
            'contract_version' => $this->contractVersion,
            'scope_digest' => $this->scopeDigest,
            'space_id' => $this->window->spaceId,
            'window_id' => $this->window->id,
            'export_partition' => $this->window->exportPartition,
            'period_ref' => $this->window->periodRef,
            'starts_at' => CatalogStore::timestamp($this->window->startsAt),
            'ends_at' => CatalogStore::timestamp($this->window->endsAt),
            'seller_ref' => $this->window->seller?->key(),
            'environment' => $this->window->environment,
            'billium_source_ref' => $this->window->billiumSource?->key(),
            'status' => $this->windowStatus,
            'generation' => $this->generation,
            'out_through' => $this->outThrough,
        ];
    }
}
