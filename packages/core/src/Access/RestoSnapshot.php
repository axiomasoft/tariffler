<?php

declare(strict_types=1);

namespace Tariffler\Core\Access;

use DateTimeImmutable;
use DateTimeZone;
use DomainException;
use SensitiveParameter;
use Tariffler\Core\Catalog\RestoTariff;
use Tariffler\Core\Catalog\SlotRegistry;
use Tariffler\Core\Data\CommandEffect;
use Tariffler\Core\Data\CommandIdentity;
use Tariffler\Core\Data\Ref;
use Tariffler\Core\Data\SignedSnapshot;
use Tariffler\Core\Enums\CommandResultCode;
use Tariffler\Core\Storage\CommandJournal;

/** Publish one venue's Plane C against an authorized tenant and venue context. */
final readonly class RestoSnapshot
{
    public function __construct(
        private SignedSnapshotExporter $exporter,
        private CommandJournal $journal,
        private string $spaceId,
        private string $tenant,
        private string $venue,
    ) {}

    public function export(
        RestoTariff $tariff,
        string $scopeKey,
        string $revision,
        int $epoch,
        ?int $maxActiveVenues,
        int $coldReserve,
        string $keyId,
        #[SensitiveParameter] string $secretKey,
    ): SignedSnapshot {
        $terms = $tariff->terms;
        $venue = $terms['venues'][$this->venue] ?? null;
        if ($terms['accountId'] !== $this->tenant || $scopeKey !== 'venue:'.$this->venue || $venue === null) {
            throw new DomainException('FOREIGN_SCOPE');
        }
        if (strlen($secretKey) !== SODIUM_CRYPTO_SIGN_SECRETKEYBYTES || $keyId === ''
            || ! preg_match('/\Atrf_rev_[0-7][0-9A-HJKMNP-TV-Z]{25}\z/', $revision) || $epoch < 1
            || ($maxActiveVenues !== null && ($maxActiveVenues < 0 || $maxActiveVenues > 100000))
            || $coldReserve < 0 || $coldReserve > 100000) {
            throw new DomainException('INVALID_ASSIGNMENT');
        }
        $zone = new DateTimeZone($terms['timezone']);
        $start = (new DateTimeImmutable($terms['periodStart']))->setTimezone($zone);
        $slots = [SlotRegistry::SLOT_APP_RESTO_CORE, 'mod:resto_orders'];
        $attrs = ['venueId' => $this->venue, 'period' => $start->format('Y-m')];
        if ($venue['deliveryFrom'] !== null) {
            $attrs['deliveryFrom'] = $venue['deliveryFrom'];
        }
        $metadata = [
            'product_code' => 'airesto',
            'scope_key' => $scopeKey,
            'scope_attrs' => $attrs,
            'catalog' => $terms['catalog'],
            'periodStart' => $terms['periodStart'],
            'periodEnd' => $terms['periodEnd'],
            'timezone' => $terms['timezone'],
            'activeVenues' => $terms['activeVenues'],
            'networkControl' => $terms['networkControl'],
            'externalLoyalty' => $venue['externalLoyalty'],
            'quoteSha256' => $terms['quoteSha256'],
            'total' => $terms['total'],
        ];
        $seats = ['limit' => $venue['activePos'], 'occupied' => $venue['activePos'], 'coldReserve' => $coldReserve];
        $quotas = ['monthly_ai_credits_minor' => '0', 'max_active_venues' => $maxActiveVenues];
        $subject = new Ref('org', 'account', $this->tenant);
        $identity = CommandIdentity::fromPayload(
            new Ref('tariffler', 'space', $this->spaceId),
            $subject,
            'resto.snapshot',
            $revision.':'.$scopeKey,
            compact('epoch', 'metadata', 'seats', 'quotas', 'slots', 'keyId'),
        );
        $receipt = $this->journal->run($identity, function () use (
            $subject, $revision, $epoch, $slots, $start, $terms, $quotas, $keyId, $secretKey, $seats, $metadata
        ): CommandEffect {
            $snapshot = $this->exporter->exportCommercialSnapshot(
                spaceId: $this->spaceId,
                subject: $subject,
                assignmentRevisionId: $revision,
                policyEpoch: $epoch,
                fundingMode: 'direct',
                activeSlots: $slots,
                issuedAt: $start,
                expiresAt: new DateTimeImmutable($terms['periodEnd']),
                quotas: $quotas,
                serviceKeyId: $keyId,
                secretKey: $secretKey,
                paidThroughPeriod: $start->format('Y-m'),
                seatOccupancy: $seats,
                metadata: $metadata,
            );

            return new CommandEffect(body: $snapshot->toArray());
        });
        if ($receipt->resultCode !== CommandResultCode::Succeeded) {
            throw new DomainException($receipt->resultCode->value);
        }
        // JSONB reads collapse empty objects into lists. Recover the exact signed object shapes.
        $data = $receipt->resultBody;
        if (! is_string($data['canonical_json'] ?? null) || ($data['key_id'] ?? null) !== $keyId) {
            throw new DomainException('INVALID_SNAPSHOT');
        }
        $data['payload'] = (array) json_decode($data['canonical_json'], flags: JSON_THROW_ON_ERROR);
        $snapshot = SignedSnapshot::fromArray($data);
        if (($snapshot->payload['scope_key'] ?? null) !== $scopeKey
            || ! (($snapshot->payload['subject'] ?? null) instanceof \stdClass)
            || ($snapshot->payload['subject']->external_id ?? null) !== $this->tenant
            || ($snapshot->payload['assignment_revision_id'] ?? null) !== $revision
            || ! SignedSnapshotExporter::verify($snapshot, sodium_crypto_sign_publickey_from_secretkey($secretKey))) {
            throw new DomainException('INVALID_SNAPSHOT');
        }

        return $snapshot;
    }
}
