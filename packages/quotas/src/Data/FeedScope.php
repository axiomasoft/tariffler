<?php

declare(strict_types=1);

namespace Tariffler\Quotas\Data;

use InvalidArgumentException;
use Tariffler\Core\Data\CanonicalJson;
use Tariffler\Core\Data\Ref;
use Tariffler\Quotas\Contracts\FeedAccessDenied;
use Tariffler\Quotas\Storage\UsageStore;

/**
 * Identifies a single authorized recipient subscription for a Tariffler billable feed.
 * Distinct recipients (e.g., two installations) never share acknowledgement state.
 */
final readonly class FeedScope
{
    public string $spaceId;

    public string $recipientRef;

    public string $environment;

    public function __construct(
        string $spaceId,
        string $recipientRef,
        public Ref $seller,
        string $environment,
        public Ref $billiumSource,
    ) {
        $this->spaceId = UsageStore::uuid($spaceId);
        $this->recipientRef = Ref::normalizeId($recipientRef);
        $this->environment = Ref::normalizeId($environment);
        if ($this->recipientRef === '' || $this->environment === '') {
            throw new InvalidArgumentException('A feed scope requires non-empty recipientRef and environment.');
        }
    }

    public function digest(): string
    {
        return CanonicalJson::commandDigest([
            'space_id' => $this->spaceId,
            'recipient_ref' => $this->recipientRef,
            'seller_ref' => $this->seller->key(),
            'environment' => $this->environment,
            'billium_source_ref' => $this->billiumSource->key(),
        ]);
    }

    public function matchesWindow(BillableWindow $window): bool
    {
        return $window->spaceId === $this->spaceId
            && $window->seller?->key() === $this->seller->key()
            && $window->environment === $this->environment
            && $window->billiumSource?->key() === $this->billiumSource->key();
    }

    public function assertMatchesWindow(BillableWindow $window): void
    {
        if (! $this->matchesWindow($window)) {
            throw new FeedAccessDenied('window_out_of_scope');
        }
    }

    /** @return array{space_id: string, recipient_ref: string, seller_ref: string, environment: string, billium_source_ref: string, scope_digest: string} */
    public function toArray(): array
    {
        return [
            'space_id' => $this->spaceId,
            'recipient_ref' => $this->recipientRef,
            'seller_ref' => $this->seller->key(),
            'environment' => $this->environment,
            'billium_source_ref' => $this->billiumSource->key(),
            'scope_digest' => $this->digest(),
        ];
    }
}
