# Signed .axlic vectors

Use the test-only Ed25519 public key ring in `keys.json`. The detached signature covers the RFC 8785 bytes of `payload`. Each file contains a single envelope followed by LF. The expected product is `aifina`.

| File | Expected result |
| --- | --- |
| `shared.axlic` | SDK and Paritone PHP common fields, payload SHA-256 `d2399ce50b671b0e55f0578bd4848f58b8f1dbccdf9f4a7e5330ec303a787395` |
| `enterprise.axlic` | SDK extended v1.1, payload SHA-256 `a5f2640c6a0da883e2c3d4d7a15f81156ae7a61438154ab8571954544ba1f070` |
| `legacy.axlic` | v1 without product, requires explicit legacy opt-in |
| `missing-product.axlic` | Signed v1.1 without product, always rejected |

The PHP issuer must reproduce the first two independent vectors byte for byte. They were signed using Python cryptography Ed25519 with the SDK schema's test seed. Object keys in these fixtures are ASCII, and numbers are safe integers. Compact sorted UTF-8 JSON therefore gives the JCS bytes.

For Rust use `TrustedKeyRing::from_json_str` and `parse_and_verify_axlic_for_product` from `axioma-licensing` at `4f8a044`. Its closed schema uses `envelopeSeq` for the instance sequence, `planeCTariffler.tarifflerPolicyEpoch` for the account policy epoch and `planeCTariffler.activeSlots` for the slot list. Use `Paritone\Core\Axlic::verify` with the shared vector. The older Paritone PHP field allowlist excludes edition and scope.
