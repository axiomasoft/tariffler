<?php

declare(strict_types=1);

namespace Tariffler\Quotas\Delivery;

use Generator;
use LogicException;
use Tariffler\Core\Database\CentralConnection;
use Tariffler\Quotas\Contracts\DeliveryEvidence;
use Tariffler\Quotas\Data\BillableWindow;
use Tariffler\Quotas\Data\DeliveryAcknowledgement;
use Tariffler\Quotas\Data\FeedScope;
use Tariffler\Quotas\Storage\StreamStore;

/**
 * Reads owner-side delivery acknowledgements from trf_delivery_receipts for a single recipient scope.
 */
final readonly class DatabaseDeliveryEvidence implements DeliveryEvidence
{
    public function __construct(
        private StreamStore $store,
        private FeedScope $scope,
    ) {}

    public function acknowledged(BillableWindow $window, string $through): DeliveryAcknowledgement
    {
        $db = CentralConnection::database(direct: true);
        if ($db->transactionLevel() === 0) {
            throw new LogicException('Delivery evidence requires the sealing transaction.');
        }
        if (! $this->scope->matchesWindow($window) || bccomp($through, $window->outThrough, 0) > 0) {
            return new DeliveryAcknowledgement('0', null, true);
        }

        $scopeDigest = $this->scope->digest();
        /** @var iterable<object{out_seq: numeric-string, committed_digest: string, receipt_ref: ?string, conflicted: bool}> $receipts */
        $receipts = $this->store->table($db, 'trf_delivery_receipts', $window->spaceId)
            ->where('window_id', $window->id)
            ->where('scope_digest', $scopeDigest)
            ->where('out_seq', '<=', $through)
            ->orderBy('out_seq')
            ->select(['out_seq', 'committed_digest', 'receipt_ref', 'conflicted'])
            ->cursor();

        $count = '0';
        $next = '1';
        $conflict = false;
        $contiguous = true;

        $digest = DeliveryDigest::pairs((static function () use ($receipts, &$count, &$next, &$conflict, &$contiguous): Generator {
            foreach ($receipts as $row) {
                if ($row->conflicted) {
                    $conflict = true;
                    $contiguous = false;

                    continue;
                }
                if ($row->receipt_ref === null || ! $contiguous || $row->out_seq !== $next) {
                    $contiguous = false;

                    continue;
                }
                $count = $next;
                $next = bcadd($next, '1', 0);
                yield [$row->out_seq, $row->committed_digest];
            }
        })());

        return new DeliveryAcknowledgement($count, ! $conflict && $count === $through ? $digest : null, $conflict);
    }
}
