<?php

declare(strict_types=1);

namespace Tariffler\Quotas\Data;

use DateTimeImmutable;
use InvalidArgumentException;
use Tariffler\Core\Data\CanonicalJson;
use Tariffler\Core\Data\Ref;
use Tariffler\Core\Storage\CatalogStore;
use Tariffler\Quotas\Funding\MinorUnits;
use Tariffler\Quotas\Storage\UsageStore;

final readonly class UsageFact
{
    /** @internal Reserved for facts derived by the gauge service. */
    public const string GAUGE_PREFIX = 'storage-gauge/';

    public string $factId;

    public ?string $attempt;

    public string $meter;

    public ?string $workRef;

    public ?string $snapshotId;

    /** @var list<SourcePosition> */
    public array $positions;

    /**
     * @param  array<string, mixed>  $breakdown
     * @param  list<SourcePosition>  $positions  The supplier position in each registered input window.
     */
    public function __construct(
        public Ref $source,
        string $factId,
        ?string $attempt,
        string $meter,
        public string $unit,
        public string $quantity,
        public DateTimeImmutable $from,
        public DateTimeImmutable $until,
        public Ref $evidence,
        public array $breakdown = [],
        ?string $workRef = null,
        public int $revision = 1,
        public ?string $predecessorDigest = null,
        ?string $snapshotId = null,
        public bool $final = true,
        array $positions = [],
    ) {
        if ($factId === '' || $attempt === '' || $workRef === '' || $meter === '' || $unit === '' || $from >= $until) {
            throw new InvalidArgumentException('Usage facts require an identity, meter, unit and nonempty interval.');
        }
        if ($revision < 1 || ($revision === 1) !== ($predecessorDigest === null)
            || ($predecessorDigest !== null && preg_match('/^[0-9a-f]{64}$/D', $predecessorDigest) !== 1)) {
            throw new InvalidArgumentException('A replacement fact requires the previous revision digest.');
        }
        MinorUnits::validate($quantity);
        CanonicalJson::encodeStoredObject((object) $breakdown);
        $this->factId = Ref::normalizeId($factId);
        $this->attempt = Ref::normalizeId($attempt);
        $this->meter = Ref::normalizeId($meter);
        $this->workRef = Ref::normalizeId($workRef);
        $this->snapshotId = $snapshotId === null ? null : UsageStore::uuid($snapshotId);
        $byWindow = [];
        foreach ($positions as $position) {
            if (isset($byWindow[$position->windowId])) {
                throw new InvalidArgumentException('A fact may carry one source position per window.');
            }
            $byWindow[$position->windowId] = $position;
        }
        ksort($byWindow, SORT_STRING);
        $this->positions = array_values($byWindow);
    }

    /** @return array<string, mixed> */
    public function input(): array
    {
        return [
            'source' => $this->source, 'fact_id' => $this->factId, 'work_ref' => $this->workRef, 'attempt' => $this->attempt,
            'meter_id' => $this->meter, 'unit' => $this->unit, 'quantity' => $this->quantity,
            'from' => CatalogStore::timestamp($this->from), 'until' => CatalogStore::timestamp($this->until),
            'evidence' => $this->evidence, 'breakdown' => (object) $this->breakdown, 'final' => $this->final,
            'revision' => (string) $this->revision, 'predecessor_digest' => $this->predecessorDigest, 'snapshot_id' => $this->snapshotId,
        ] + ($this->positions === [] ? [] : [
            'source_positions' => array_map(static fn (SourcePosition $position): array => $position->input(), $this->positions),
        ]);
    }
}
