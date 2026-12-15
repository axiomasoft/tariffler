<?php

declare(strict_types=1);

namespace Tariffler\Tests\Unit;

use DateTimeImmutable;
use DomainException;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Tariffler\Core\Catalog\Tariff1c;

final class Tariff1cTest extends TestCase
{
    public function test_matrix(): void
    {
        $expect = [
            'base' => [1, ['app:accounting']],
            'prof' => [10, ['app:accounting']],
            'enterprise' => [null, ['app:accounting', 'conf:enterprise']],
            'trial_30d' => [null, ['addon:ai_subscription', 'app:accounting', 'conf:enterprise']],
            'demo_forever' => [1, ['app:accounting']],
        ];
        self::assertSame(array_keys($expect), array_keys(Tariff1c::EDITIONS));
        foreach ($expect as $edition => $expected) {
            $plan = new Tariff1c($edition);
            self::assertSame($expected, [$plan->orgs, $plan->slots]);
        }
        foreach ([1, 5, 10, 20, 50, 100, 300] as $n) {
            self::assertSame(['max_active_orgs' => 10, 'max_concurrent_seats' => $n], (new Tariff1c('prof', $n))->quotas());
        }
        $cloud = new Tariff1c('prof', 1, ['addon:seat_single', 'addon:ai_metered'], true);
        self::assertSame(2, $cloud->seats);
        self::assertSame(['addon:ai_metered', 'addon:seat_single', 'app:accounting'], $cloud->slots);
    }

    #[TestWith(['base', 5, [], true, 'SINGLE_SEAT_ONLY'])]
    #[TestWith(['base', 1, ['addon:seat_single'], true, 'SINGLE_SEAT_ONLY'])]
    #[TestWith(['prof', 2, [], true, 'INVALID_SEAT_PACK'])]
    #[TestWith(['prof', 1, ['addon:seat_single'], false, 'INVALID_SINGLE_SEAT'])]
    #[TestWith(['prof', 5, ['addon:seat_single'], true, 'INVALID_SINGLE_SEAT'])]
    #[TestWith(['prof', 1, ['conf:enterprise'], true, 'EDITION_SLOT_RESERVED'])]
    #[TestWith(['demo_forever', 1, ['addon:ai_subscription'], true, 'DEMO_SANDBOX_ONLY'])]
    public function test_ineligible(string $edition, int $pack, array $addons, bool $cloud, string $reason): void
    {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessageMatches('/^'.$reason.'$/D');
        new Tariff1c($edition, $pack, $addons, $cloud);
    }

    public function test_effective_dates_and_atcp(): void
    {
        $base = new Tariff1c('base');
        $prof = new Tariff1c('prof');
        $ai = new Tariff1c('prof', 1, ['addon:ai_subscription']);
        $team = new Tariff1c('prof', 10);
        $now = new DateTimeImmutable('2026-12-15T10:00:00Z');
        $end = new DateTimeImmutable('2027-01-01T00:00:00Z');
        foreach ([[$base, $prof], [$prof, $ai], [$prof, $team], [$team, new Tariff1c('enterprise', 10)]] as [$from, $to]) {
            $upgrade = $from->changeTo($to, $now, $end);
            self::assertSame(['EffectiveImmediately', 1797328800], [$upgrade['status'], $upgrade['validFrom']->getTimestamp()]);
            $downgrade = $to->changeTo($from, $now, $end);
            self::assertSame(['PENDING_EOP', 1798761600], [$downgrade['status'], $downgrade['validFrom']->getTimestamp()]);
        }
        $renewed = $base->regcontent($now, new DateTimeImmutable('2025-01-01Z'));
        self::assertSame('2027-12-15T10:00:00Z', $renewed['updatesUntil']);
        self::assertTrue($renewed['stalePackReadWriteAllowed']);
        self::assertSame('2028-01-01T00:00:00Z', $prof->regcontent($now, $end)['updatesUntil']);
        self::assertSame('2027-01-14T10:00:00Z', (new Tariff1c('trial_30d'))->regcontent($now)['updatesUntil']);
        self::assertSame([], (new Tariff1c('demo_forever'))->regcontent($now)['channels']);
    }
}
