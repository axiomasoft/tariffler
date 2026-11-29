<?php

declare(strict_types=1);

namespace Tariffler\Quotas\Tests\Unit;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Tariffler\Quotas\Usage\AllocateUsage;

final class AllocateUsageTest extends TestCase
{
    public function test_preserves_all_38_digits_and_only_exports_the_billable_change(): void
    {
        $result = (new AllocateUsage)->allocate(
            '99999999999999999999999999999999999999',
            '99999999999999999999999999999999999990',
            '9',
            '99999999999999999999999999999999999989',
            '2',
            '1',
            '6',
        );

        self::assertSame('99999999999999999999999999999999999990', $result['included']);
        self::assertSame('8', $result['billable']);
        self::assertSame('1', $result['unresolved']);
        self::assertSame('6', $result['billable_delta']);
        self::assertSame('8', $result['export_quantity']);
        self::assertSame(1, $result['new_billable_lines']);
    }

    #[TestWith(['-1'])]
    #[TestWith(['1e3'])]
    #[TestWith(['01'])]
    #[TestWith(['100000000000000000000000000000000000000'])]
    public function test_rejects_quantities_outside_the_canonical_domain(string $quantity): void
    {
        $this->expectException(InvalidArgumentException::class);

        (new AllocateUsage)->allocate($quantity, '200', '300', '0', '0', '200', '300');
    }
}
