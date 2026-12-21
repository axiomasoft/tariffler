<?php

declare(strict_types=1);

namespace Tariffler\Core\Catalog;

use DateTimeImmutable;
use DomainException;
use Tariffler\Core\Data\CanonicalJson;

/**
 * B4 development terms. Billium owns rating and settlement.
 *
 * @phpstan-type Money array{currency:string,minor:string}
 * @phpstan-type Catalog array{version:string,prices:array<string,Money>,networkControlFrom:int,roundingMode:string,...}
 * @phpstan-type Venue array{activePos:int,deliveryFrom:?string,externalLoyalty:bool}
 */
final readonly class RestoTariff
{
    private const array PRICES = [
        'venue' => '10000', 'hosting' => '3000', 'extraPos' => '2000', 'delivery' => '1500',
    ];

    /**
     * @param array{catalog:Catalog,accountId:string,periodStart:string,periodEnd:string,timezone:string,
     *     activeVenues:int,networkControl:bool,venues:array<string,Venue>,quoteSha256:string,total:Money} $terms
     */
    private function __construct(public array $terms) {}

    /** @return Catalog */
    public static function catalog(bool $paidConnector = false): array
    {
        return [
            'version' => $paidConnector ? 'B4.demo.paid.v1' : 'B4.demo.free.v1',
            'demoOnly' => true,
            'unit' => 'active_venue_per_contract_month',
            'includedActivePosPerVenue' => 1,
            'coldReserveRatio' => null, // Pending owner decision. Never count reserve as occupied.
            'prices' => array_map(self::money(...), self::PRICES + [
                'externalLoyalty' => $paidConnector ? '1000' : '0',
            ]),
            'bundle' => ['optIn' => true, 'discountPercent' => 20, 'selected' => false],
            'nightSla' => null,
            'compensation' => null,
            'networkControlFrom' => 5,
            'turnoverPercent' => 0,
            'roundingMode' => 'HALF_EVEN',
        ];
    }

    /** @return Money */
    private static function money(string $minor): array
    {
        return ['minor' => $minor, 'currency' => 'RUB'];
    }

    /**
     * Reconcile a trusted Billium QuoteSnapshot projection against the T17 contract.
     * Venues are in contract order. The first two have an additional POS and delivery,
     * the first has external loyalty. The third adds delivery on a local calendar day.
     *
     * @param  array<int,string>  $venues
     * @param  array<string,mixed>  $quote
     */
    public static function reconcile(
        string $tenant,
        array $venues,
        DateTimeImmutable $start,
        DateTimeImmutable $activation,
        array $quote,
        bool $paidConnector = false,
    ): self {
        if (! preg_match('/\Aten_[0-7][0-9A-HJKMNP-TV-Z]{25}\z/', $tenant)
            || ! array_is_list($venues) || count($venues) < 3 || count($venues) > 100000
            || ! is_array($quote['lines'] ?? null) || ! array_is_list($quote['lines'])
            || ! is_array($quote['total_amount'] ?? null)) {
            throw new DomainException('INVALID_CONTRACT');
        }
        foreach ($venues as $venue) {
            if (! preg_match('/\Aven_[0-7][0-9A-HJKMNP-TV-Z]{25}\z/', $venue)) {
                throw new DomainException('INVALID_VENUE');
            }
        }
        if (count(array_unique($venues)) !== count($venues)) {
            throw new DomainException('DUPLICATE_VENUE');
        }
        if ($start->format('d H:i:s.u') !== '01 00:00:00.000000') {
            throw new DomainException('INVALID_PERIOD');
        }
        $end = $start->modify('+1 month');
        $day = $activation->setTimezone($start->getTimezone())->setTime(0, 0);
        $effective = max($day, $start);
        $days = $start->diff($end)->days;
        $remaining = $effective >= $end ? 0 : $effective->diff($end)->days;
        $catalog = self::catalog($paidConnector);
        if (($quote['source_revision'] ?? null) !== $catalog['version']
            || ($quote['billing_account_ref'] ?? null) !== $tenant
            || ($quote['currency'] ?? null) !== 'RUB'
            || ($quote['period_start'] ?? null) !== $start->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z')
            || ($quote['period_end'] ?? null) !== $end->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z')) {
            throw new DomainException('QUOTE_BASIS_MISMATCH');
        }

        $expected = [];
        $scopes = [];
        foreach ($venues as $i => $venue) {
            $delivery = $i < 2 || ($i === 2 && $remaining > 0);
            $scopes[$venue] = [
                'activePos' => $i < 2 ? 2 : 1,
                'deliveryFrom' => $delivery ? ($i === 2 ? $effective : $start)->format('Y-m-d') : null,
                'externalLoyalty' => $i === 0,
            ];
            $expected[$venue.'.venue'] = [1, 1];
            $expected[$venue.'.hosting'] = [1, 1];
            if ($i < 2) {
                $expected[$venue.'.extraPos'] = [1, 1];
            }
            if ($delivery) {
                $expected[$venue.'.delivery'] = $i === 2 ? [$remaining, $days] : [1, 1];
            }
            if ($i === 0) {
                $expected[$venue.'.externalLoyalty'] = [1, 1];
            }
        }
        $sum = 0;
        foreach ($quote['lines'] as $line) {
            if (! is_array($line) || ! is_array($line['base_amount'] ?? null) || ! is_array($line['amount'] ?? null)) {
                throw new DomainException('INVALID_QUOTE_LINE');
            }
            $ref = $line['line_ref'] ?? '';
            if (! is_string($ref) || ! isset($expected[$ref])) {
                throw new DomainException('UNEXPECTED_QUOTE_LINE');
            }
            [$n, $d] = $expected[$ref];
            unset($expected[$ref]);
            $price = $catalog['prices'][explode('.', $ref)[1]];
            $minor = $line['amount']['minor'] ?? null;
            if (($line['quantity'] ?? null) !== '1' || ($line['numerator'] ?? null) !== (string) $n
                || ($line['denominator'] ?? null) !== (string) $d
                || ($line['rounding_mode'] ?? null) !== $catalog['roundingMode']
                || ($line['base_amount']['currency'] ?? null) !== 'RUB'
                || ($line['base_amount']['minor'] ?? null) !== $price['minor']
                || ! is_string($minor) || ! preg_match('/\A(?:0|[1-9][0-9]{0,4})\z/', $minor)
                || ($line['amount']['currency'] ?? null) !== 'RUB') {
                throw new DomainException('QUOTE_LINE_MISMATCH');
            }
            // Validate Billium's result within half a minor unit, ties to even.
            $distance = 2 * abs((int) $minor * $d - (int) $price['minor'] * $n);
            if ($distance > $d || ($distance === $d && (int) $minor % 2 !== 0)) {
                throw new DomainException('QUOTE_AMOUNT_MISMATCH');
            }
            $sum += (int) $minor;
        }
        if ($expected !== [] || ($quote['total_amount']['minor'] ?? null) !== (string) $sum
            || ($quote['total_amount']['currency'] ?? null) !== 'RUB') {
            throw new DomainException('QUOTE_TOTAL_MISMATCH');
        }

        return new self([
            'catalog' => $catalog,
            'accountId' => $tenant,
            'periodStart' => $quote['period_start'],
            'periodEnd' => $quote['period_end'],
            'timezone' => $start->getTimezone()->getName(),
            'activeVenues' => count($venues),
            'networkControl' => count($venues) >= $catalog['networkControlFrom'],
            'venues' => $scopes,
            'quoteSha256' => CanonicalJson::digest($quote),
            'total' => self::money((string) $sum),
        ]);
    }
}
