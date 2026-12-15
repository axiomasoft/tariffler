# Tariffler Legacy UUID ↔ Paritone `PrefixedUlid` Bridge Contract (`v1`)

Tariffler PostgreSQL tables (`trf_*`) store 128-bit `uuid` columns (including `trf_reservations.id` referenced by `DispatchReservation::input()`), while Paritone wire contracts require `PrefixedUlid` values from `identifier-registry.v1.json`.

## Bijective 128-Bit Mapping

1. **UUID → `PrefixedUlid`:** Decode canonical lowercase RFC 4122 UUID (`32` hex digits = `128` big-endian bits). Encode the top `3` bits as the first Crockford Base32 character (`0`–`7`) and the remaining `125` bits as `25` Crockford Base32 characters (`0123456789ABCDEFGHJKMNPQRSTVWXYZ`). Prepend the entity's registered prefix.
2. **`PrefixedUlid` → UUID:** Verify the prefix matches the expected entity and the body matches `^[0-7][0-9A-HJKMNP-TV-Z]{25}$` (strict uppercase Crockford, rejecting `I`/`L`/`O`/`U` and values `> 7ZZZZZZZZZZZZZZZZZZZZZZZZZ`). Reconstruct the `128` bits into canonical lowercase `8-4-4-4-12` hex UUID.

## Entity Prefix Table (`identifier-registry.v1.json`)

| Tariffler Entity | Paritone Prefix | Registry Semantics |
|---|---|---|
| `tenant` | `ten_` | Tenant / `.axlic.accountId` (never `acc_`) |
| `reservation` | `ail_` | AI Reservation Lease (`trf_reservations.id`, `DispatchReservation`) |
| `seat_allocation` | `lse_` | SeatLease (`trf_seat_allocations.id`) |
| `consent` | `cns_` | Consent (`trf_consents.id`) |
| `payer` | `pyr_` | Payer (`payer_ref`) |
| `organization` | `org_` | Organization |
| `user` | `usr_` | User |
| `instance` | `inst_` | Instance |
