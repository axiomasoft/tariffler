<?php

declare(strict_types=1);

namespace Tariffler\Core\Tests\Access;

use DateTimeImmutable;
use DateTimeZone;
use DomainException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tariffler\Core\Catalog\RestoTariff;

final class RestoTariffTest extends TestCase
{
    private const string ROOT = __DIR__.'/../../../../tests/fixtures/resto/';

    private const string TENANT = 'ten_01J00000000000000000000001';

    private const string THIRD = 'ven_01J00000000000000000000003';

    private function fixture(string $name = 't17-quote'): array
    {
        return json_decode(file_get_contents(self::ROOT.$name.'.json'), true, flags: JSON_THROW_ON_ERROR);
    }

    private function terms(array $fixture, bool $paid = false): array
    {
        $quote = $fixture['quote'];

        return RestoTariff::reconcile(
            self::TENANT,
            $fixture['venues'],
            (new DateTimeImmutable($quote['period_start']))->setTimezone(new DateTimeZone($fixture['timezone'])),
            new DateTimeImmutable($fixture['activation']),
            $quote,
            $paid,
        )->terms;
    }

    public function test_b4_catalog_and_t17_quote_projections(): void
    {
        self::assertSame($this->fixture('B4.demo.free.v1'), RestoTariff::catalog());
        self::assertSame($this->fixture('B4.demo.paid.v1'), RestoTariff::catalog(true));
        $terms = $this->terms($this->fixture());
        self::assertSame(['minor' => '72750', 'currency' => 'RUB'], $terms['total']);
        self::assertSame(0, $terms['catalog']['turnoverPercent']);
        self::assertNull($terms['catalog']['coldReserveRatio']);
        self::assertFalse($terms['catalog']['bundle']['selected']);
        self::assertTrue($terms['networkControl']);
        self::assertSame(5, $terms['activeVenues']);
        self::assertSame([
            ['activePos' => 2, 'deliveryFrom' => '2026-09-01', 'externalLoyalty' => true],
            ['activePos' => 2, 'deliveryFrom' => '2026-09-01', 'externalLoyalty' => false],
            ['activePos' => 1, 'deliveryFrom' => '2026-09-16', 'externalLoyalty' => false],
            ['activePos' => 1, 'deliveryFrom' => null, 'externalLoyalty' => false],
            ['activePos' => 1, 'deliveryFrom' => null, 'externalLoyalty' => false],
        ], array_values($terms['venues']));
        $next = $this->terms($this->fixture('t17-october-quote'));
        self::assertSame('73500', $next['total']['minor']);
        self::assertSame('2026-10-01', $next['venues'][self::THIRD]['deliveryFrom']);
        self::assertSame('2026-10-31T23:00:00Z', $next['periodEnd']);
    }

    public static function boundaries(): iterable
    {
        yield ['2026-08-31T22:00:00Z', '30', '1500', '73500', '2026-09-01'];
        yield ['2026-09-15T21:59:59Z', '16', '800', '72800', '2026-09-15'];
        yield ['2026-09-15T22:00:00Z', '15', '750', '72750', '2026-09-16'];
        yield ['2026-09-30T21:59:59Z', '1', '50', '72050', '2026-09-30'];
        yield ['2026-09-30T22:00:00Z', '0', '0', '72000', null];
    }

    #[DataProvider('boundaries')]
    public function test_only_third_venue_changes_on_contract_day(
        string $instant, string $days, string $amount, string $total, ?string $from,
    ): void {
        $fixture = $this->fixture();
        $fixture['activation'] = $instant;
        $fixture['quote']['total_amount']['minor'] = $total;
        foreach ($fixture['quote']['lines'] as $index => $line) {
            if ($line['line_ref'] === self::THIRD.'.delivery') {
                $fixture['quote']['lines'][$index]['numerator'] = $days;
                $fixture['quote']['lines'][$index]['amount']['minor'] = $amount;
                if ($days === '0') {
                    array_splice($fixture['quote']['lines'], $index, 1);
                }
            }
        }
        $terms = $this->terms($fixture);
        self::assertSame($total, $terms['total']['minor']);
        self::assertSame(['2026-09-01', '2026-09-01', $from, null, null], array_column($terms['venues'], 'deliveryFrom'));
    }

    public function test_paid_connector_once_and_four_venue_threshold(): void
    {
        $fixture = $this->fixture();
        $fixture['quote']['source_revision'] = 'B4.demo.paid.v1';
        $fixture['quote']['lines'][4]['base_amount']['minor'] = '1000';
        $fixture['quote']['lines'][4]['amount']['minor'] = '1000';
        $fixture['quote']['total_amount']['minor'] = '73750';
        self::assertSame('73750', $this->terms($fixture, true)['total']['minor']);
        array_pop($fixture['venues']);
        array_splice($fixture['quote']['lines'], -2);
        $fixture['quote']['total_amount']['minor'] = '60750';
        $four = $this->terms($fixture, true);
        self::assertFalse($four['networkControl']);
        self::assertSame(4, $four['activeVenues']);
        self::assertSame('60750', $four['total']['minor']);
    }

    public function test_rejects_a_balanced_but_incorrect_line(): void
    {
        $fixture = $this->fixture();
        $fixture['quote']['lines'][11]['amount']['minor'] = '751';
        $fixture['quote']['total_amount']['minor'] = '72751';
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('QUOTE_AMOUNT_MISMATCH');
        $this->terms($fixture);
    }

    public function test_rejects_total_drift(): void
    {
        $fixture = $this->fixture();
        $fixture['quote']['total_amount']['minor'] = '72751';
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('QUOTE_TOTAL_MISMATCH');
        $this->terms($fixture);
    }

    public function test_rejects_delivery_moved_to_another_venue(): void
    {
        $fixture = $this->fixture();
        $fixture['quote']['lines'][11]['line_ref'] = 'ven_01J00000000000000000000004.delivery';
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('UNEXPECTED_QUOTE_LINE');
        $this->terms($fixture);
    }

    public function test_rejects_foreign_quote(): void
    {
        $fixture = $this->fixture();
        $fixture['quote']['billing_account_ref'] = 'ten_01J00000000000000000000002';
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('QUOTE_BASIS_MISMATCH');
        $this->terms($fixture);
    }
}
