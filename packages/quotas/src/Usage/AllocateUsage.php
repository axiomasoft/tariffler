<?php

declare(strict_types=1);

namespace Tariffler\Quotas\Usage;

use Tariffler\Quotas\Funding\MinorUnits;

final class AllocateUsage
{
    /**
     * @return array{included: numeric-string, billable: numeric-string, unresolved: numeric-string,
     *     billable_delta: numeric-string, export_quantity: ?numeric-string, new_billable_lines: int, reason: ?string}
     */
    public function allocate(
        string $quantity,
        string $includedMax,
        string $billableMax,
        string $previousIncluded,
        string $previousBillable,
        string $freeIncluded,
        string $freeBillable,
    ): array {
        $quantity = MinorUnits::validate($quantity);
        $includedMax = MinorUnits::validate($includedMax);
        $billableMax = MinorUnits::validate($billableMax);
        $previousIncluded = MinorUnits::validate($previousIncluded);
        $previousBillable = MinorUnits::validate($previousBillable);
        $included = MinorUnits::min(MinorUnits::min($quantity, $includedMax), bcadd($previousIncluded, MinorUnits::validate($freeIncluded), 0));
        $overage = MinorUnits::max('0', bcsub($quantity, $includedMax, 0));
        $billable = MinorUnits::min(MinorUnits::min($overage, $billableMax), bcadd($previousBillable, MinorUnits::validate($freeBillable), 0));
        $unresolved = bcsub(bcsub($quantity, $included, 0), $billable, 0);

        return [
            'included' => $included, 'billable' => $billable, 'unresolved' => $unresolved,
            'billable_delta' => bcsub($billable, $previousBillable, 0),
            'export_quantity' => $billable === $previousBillable ? null : $billable,
            'new_billable_lines' => $billable === $previousBillable ? 0 : 1,
            'reason' => $unresolved === '0' ? null : (bccomp($unresolved, MinorUnits::max('0', bcsub($overage, $billableMax, 0)), 0) === 0
                ? 'above_original_maximum' : 'original_capacity_unavailable'),
        ];
    }
}
