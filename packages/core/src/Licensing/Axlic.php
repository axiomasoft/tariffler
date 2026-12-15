<?php

declare(strict_types=1);

namespace Tariffler\Core\Licensing;

use DomainException;
use stdClass;
use Tariffler\Core\Data\CanonicalJson;

/** Verified canonical .axlic. The SDK wire names for the two independent counters are fixed. */
final readonly class Axlic
{
    public const string SCHEMA = 'axioma.entitlement.envelope.v1.1';

    public const string LEGACY = 'axioma.entitlement.envelope.v1';

    private function __construct(
        public string $payloadJcs,
        public int $accountPolicyEpoch,
        public int $instanceEnvelopeSeq,
    ) {}

    /** @param array<string,string> $trustedKeys Raw Ed25519 public keys indexed by keyId. */
    public static function verify(string $json, array $trustedKeys, string $expectedProductCode, bool $allowLegacyV1 = false): self
    {
        if (! preg_match('/^[a-z][a-z0-9_-]{1,31}$/D', $expectedProductCode)) {
            throw new DomainException('INVALID_PRODUCT_CODE', 403);
        }
        $envelope = json_decode($json, flags: JSON_THROW_ON_ERROR);
        if (! $envelope instanceof stdClass || count(get_object_vars($envelope)) !== 4
            || ($envelope->envelopeVersion ?? null) !== 1 || ! is_string($envelope->keyId ?? null)
            || ! is_string($envelope->signatureEd25519 ?? null) || ! ($envelope->payload ?? null) instanceof stdClass
            || self::hasDuplicateKeys($json, $envelope)) {
            throw new DomainException('INVALID_AXLIC');
        }
        $payload = $envelope->payload;
        $bytes = CanonicalJson::encode($payload);
        if (! self::authenticated($bytes, $envelope->signatureEd25519, $trustedKeys[$envelope->keyId] ?? '')) {
            throw new DomainException('INVALID_SIGNATURE', 403);
        }
        if (($payload->schema ?? null) === self::LEGACY && ! $allowLegacyV1) {
            throw new DomainException('LEGACY_DISABLED', 403);
        }
        [$epoch, $seq] = AxlicContract::validate($envelope->keyId, $payload);
        if (isset($payload->productCode) && $payload->productCode !== $expectedProductCode) {
            throw new ProductMismatch;
        }

        return new self($bytes, $epoch, $seq);
    }

    private static function hasDuplicateKeys(string $json, stdClass $envelope): bool
    {
        // Each member contributes one colon outside strings. Decoding can only
        // decrease this count if an object key was overwritten (including escaped aliases).
        $members = <<<'REGEX'
            ~"(?:[^"\\]++|\\.)*+"(*SKIP)(*F)|:~
            REGEX;
        $before = preg_match_all($members, $json);
        $after = preg_match_all($members, CanonicalJson::encode($envelope));

        return $before === false || $before !== $after;
    }

    /** @internal */
    public static function authenticated(string $bytes, string $base64, string $publicKey): bool
    {
        $sig = base64_decode($base64, true);

        return $sig !== false && strlen($sig) === SODIUM_CRYPTO_SIGN_BYTES && base64_encode($sig) === $base64
            && strlen($publicKey) === SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES
            && sodium_crypto_sign_verify_detached($sig, $bytes, $publicKey);
    }
}
