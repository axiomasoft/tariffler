<?php

declare(strict_types=1);

namespace Tariffler\Core\Catalog;

use DateTimeImmutable;
use DomainException;

/** A configured catalogue selection. Trial and demo are entry modes, outside the paid ladder. */
final readonly class Tariff1c
{
    public const array SEAT_PACKS = [1, 5, 10, 20, 50, 100, 300];

    public const array EDITIONS = [
        'base' => ['rank' => 1, 'orgs' => 1, 'studio' => false, 'contour' => 'standalone_solo'],
        'prof' => ['rank' => 2, 'orgs' => 10, 'studio' => true, 'contour' => 'smb_team'],
        'enterprise' => ['rank' => 3, 'orgs' => null, 'studio' => true, 'contour' => 'onprem_enterprise'],
        'trial_30d' => ['rank' => 0, 'orgs' => null, 'studio' => true, 'contour' => 'onprem_enterprise'],
        'demo_forever' => ['rank' => 0, 'orgs' => 1, 'studio' => false, 'contour' => 'standalone_solo'],
    ];

    public int $seats;

    public ?int $orgs;

    /** @var list<string> */
    public array $slots;

    /** @param list<string> $addons */
    public function __construct(
        public string $edition,
        int $seatPack = 1,
        array $addons = [],
        bool $cloudOrDev = false,
    ) {
        $terms = self::EDITIONS[$edition] ?? throw new DomainException('UNKNOWN_EDITION');
        if (! in_array($seatPack, self::SEAT_PACKS, true)) {
            throw new DomainException('INVALID_SEAT_PACK');
        }
        $addons = array_map(trim(...), $addons);
        $single = in_array('addon:seat_single', $addons, true);
        if ($single && ($seatPack !== 1 || ! $cloudOrDev || count(array_keys($addons, 'addon:seat_single', true)) !== 1)) {
            throw new DomainException('INVALID_SINGLE_SEAT');
        }
        $this->seats = $seatPack + (int) $single;
        $this->orgs = $terms['orgs'];
        if (! $terms['studio'] && $this->seats !== 1) {
            throw new DomainException('SINGLE_SEAT_ONLY');
        }
        if ($edition === 'demo_forever' && $addons !== []) {
            throw new DomainException('DEMO_SANDBOX_ONLY');
        }
        if (in_array('conf:enterprise', $addons, true)) {
            throw new DomainException('EDITION_SLOT_RESERVED');
        }
        $slots = [SlotRegistry::SLOT_APP_ACCOUNTING, ...$addons];
        if (in_array($edition, ['enterprise', 'trial_30d'], true)) {
            $slots[] = 'conf:enterprise';
        }
        if ($edition === 'trial_30d') {
            $slots[] = 'addon:ai_subscription';
        }
        $this->slots = SlotRegistry::normalizeActiveSlots($slots);
    }

    /** @return array{max_active_orgs: ?int, max_concurrent_seats: int} */
    public function quotas(): array
    {
        return ['max_active_orgs' => $this->orgs, 'max_concurrent_seats' => $this->seats];
    }

    /** @return array{status: string, validFrom: DateTimeImmutable} For AssignPlan::input and AssignPlan::assign. */
    public function changeTo(self $next, DateTimeImmutable $now, DateTimeImmutable $periodEnd): array
    {
        if ($periodEnd <= $now) {
            throw new DomainException('PERIOD_ALREADY_ENDED');
        }
        $paid = self::EDITIONS[$this->edition]['rank'] > 0;
        $defer = $paid && (self::EDITIONS[$next->edition]['rank'] < self::EDITIONS[$this->edition]['rank']
            || $next->seats < $this->seats
            || array_diff($this->slots, $next->slots, ['addon:seat_single']) !== []);

        return $defer
            ? ['status' => 'PENDING_EOP', 'validFrom' => $periodEnd]
            : ['status' => 'EffectiveImmediately', 'validFrom' => $now];
    }

    /**
     * Annual .atcp renewal starts at the later of payment and existing coverage. No arrears.
     *
     * @return array<string,mixed>
     */
    public function regcontent(DateTimeImmutable $paidAt, ?DateTimeImmutable $coveredUntil = null): array
    {
        $start = $coveredUntil !== null && $coveredUntil > $paidAt ? $coveredUntil : $paidAt;
        $until = match ($this->edition) {
            'trial_30d' => $paidAt->modify('+30 days'),
            'demo_forever' => $paidAt,
            default => $start->modify('+1 year'),
        };

        return [
            'channels' => $this->edition === 'demo_forever' ? [] : ['atcp'],
            'updatesUntil' => gmdate('Y-m-d\TH:i:s\Z', $until->getTimestamp()),
            'lawWatchDeltasEnabled' => false,
            'deliveryChannel' => 'offline_xml_pdf417_only',
            'tksSubmissionOrgsQuota' => 0,
            'stalePackReadWriteAllowed' => true,
        ];
    }
}
