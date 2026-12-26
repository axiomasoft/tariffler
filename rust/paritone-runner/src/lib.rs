#![forbid(unsafe_code)]

use anyhow::{Context, Result, bail, ensure};
use serde_json::{Map, Value as Json, json};
use sha2::{Digest, Sha256};
use std::collections::BTreeMap;
use std::path::Path;

const CROCKFORD: &[u8; 32] = b"0123456789ABCDEFGHJKMNPQRSTVWXYZ";
const ENTITY_PREFIXES: &[(&str, &str)] = &[
    ("tenant", "ten_"),
    ("reservation", "ail_"),
    ("seat_allocation", "lse_"),
    ("consent", "cns_"),
    ("payer", "pyr_"),
    ("organization", "org_"),
    ("user", "usr_"),
    ("instance", "inst_"),
];

struct Res(u128, String, Option<String>, String, i64, i64);

fn s<'a>(v: &'a Json, k: &str) -> Result<&'a str> {
    v[k].as_str().with_context(|| k.to_string())
}

fn i(v: &Json, k: &str) -> Result<i64> {
    v[k].as_i64().with_context(|| k.to_string())
}

fn u(v: &Json) -> Result<u128> {
    let r = v.as_str().context("uint")?;
    ensure!(r == "0" || (!r.starts_with('0') && r.bytes().all(|b| b.is_ascii_digit())));
    Ok(r.parse()?)
}

fn add_seconds_utc(iso: &str, secs: i64) -> Result<String> {
    let b = iso.as_bytes();
    ensure!(b.len() == 20 && [b[4], b[7], b[10], b[13], b[16], b[19]] == *b"--T::Z");
    let p = |a, z| iso[a..z].parse::<i64>();
    let (y, m, d) = (p(0, 4)?, p(5, 7)?, p(8, 10)?);
    let y0 = y - i64::from(m <= 2);
    let (era, yoe) = (y0.div_euclid(400), y0.rem_euclid(400));
    let doy = (153 * (m + if m > 2 { -3 } else { 9 }) + 2) / 5 + d - 1;
    let days = era * 146_097 + yoe * 365 + yoe / 4 - yoe / 100 + doy - 719_468;
    let total = days * 86_400 + p(11, 13)? * 3600 + p(14, 16)? * 60 + p(17, 19)? + secs;
    let (z, rem) = (total.div_euclid(86_400) + 719_468, total.rem_euclid(86_400));
    let (e2, doe) = (z.div_euclid(146_097), z.rem_euclid(146_097));
    let yoe2 = (doe - doe / 1460 + doe / 36_524 - doe / 146_096) / 365;
    let doy2 = doe - (365 * yoe2 + yoe2 / 4 - yoe2 / 100);
    let mp = (5 * doy2 + 2) / 153;
    let d2 = doy2 - (153 * mp + 2) / 5 + 1;
    let m2 = mp + if mp < 10 { 3 } else { -9 };
    let y2 = yoe2 + e2 * 400 + i64::from(m2 <= 2);
    let (hh, mm, ss) = (rem / 3600, (rem % 3600) / 60, rem % 60);
    Ok(format!("{y2:04}-{m2:02}-{d2:02}T{hh:02}:{mm:02}:{ss:02}Z"))
}

fn reject(res: &mut Vec<Json>, errs: &mut Vec<Json>, code: &str) {
    res.push(json!("reject"));
    errs.push(json!(code));
}

pub fn run_behavior(path: &Path) -> Result<String> {
    let sc: Json = serde_json::from_slice(&std::fs::read(path)?)?;
    let (mut clock, seed, init) = (
        s(&sc, "clock")?.to_string(),
        s(&sc, "id_seed")?,
        &sc["initialState"],
    );
    let (mut plan, mut epoch) = (
        s(init, "active_plan")?.to_string(),
        i(init, "policy_epoch")?,
    );
    let (mut granted, mut held) = (u(&init["granted"])?, u(&init["held"])?);
    let (used, expired, frozen) = (u(&init["used"])?, u(&init["expired"])?, u(&init["frozen"])?);
    let (mut resv, mut journal) = (
        BTreeMap::<String, Res>::new(),
        BTreeMap::<String, String>::new(),
    );
    if let Some(map) = init["reservations"].as_object() {
        for (id, r) in map {
            let att = r["attempt"].as_str().map(str::to_string);
            let rec = Res(
                u(&r["amount"])?,
                s(r, "state")?.into(),
                att,
                s(r, "lease_until")?.into(),
                i(r, "state_version")?,
                i(r, "fence")?,
            );
            resv.insert(id.clone(), rec);
        }
    }
    let (mut results, mut events, mut errors, mut seq) = (vec![], vec![], vec![], 0u64);

    for cmd in sc["commands"].as_array().context("commands")? {
        let committed = held + used + expired + frozen;
        match s(cmd, "op")? {
            "reserve" => {
                let (k, d, amt) = (s(cmd, "op_key")?, s(cmd, "digest")?, u(&cmd["amount"])?);
                let ls = cmd["lease_seconds"].as_i64().unwrap_or(30);
                if let Some(prev) = journal.get(k) {
                    if prev == d {
                        results.push(json!("noop"));
                    } else {
                        reject(&mut results, &mut errors, "IDEMPOTENCY_CONFLICT");
                    }
                    continue;
                }
                if amt == 0 || amt > granted.saturating_sub(committed) {
                    let code = if amt == 0 {
                        "INVALID_AMOUNT"
                    } else {
                        "INSUFFICIENT_QUOTA"
                    };
                    reject(&mut results, &mut errors, code);
                    continue;
                }
                seq += 1;
                let (id, until) = (format!("{seed}-{seq}"), add_seconds_utc(&clock, ls)?);
                held += amt;
                resv.insert(id.clone(), Res(amt, "held".into(), None, until, 1, 1));
                journal.insert(k.into(), d.into());
                results.push(json!("succeeded"));
                events.push(json!({"type":"reservation.held","reservation_id":id,"amount":amt.to_string(),"at":clock}));
            }
            "dispatch" => {
                let (id, att) = (s(cmd, "reservation_id")?, s(cmd, "attempt")?);
                let (ver, fence) = (i(cmd, "expected_state_version")?, i(cmd, "expected_fence")?);
                let dls = cmd["dispatch_lease_seconds"].as_i64().unwrap_or(60);
                let Some(r) = resv.get_mut(id) else {
                    reject(&mut results, &mut errors, "RESERVATION_NOT_FOUND");
                    continue;
                };
                if r.1 != "held" || r.4 != ver || r.5 != fence || clock >= r.3 {
                    reject(&mut results, &mut errors, "CAS_CONFLICT");
                    continue;
                }
                (r.1, r.2, r.3, r.4, r.5) = (
                    "dispatching".into(),
                    Some(att.into()),
                    add_seconds_utc(&clock, dls)?,
                    r.4 + 1,
                    r.5 + 1,
                );
                results.push(json!("succeeded"));
                events.push(json!({"type":"reservation.dispatching","reservation_id":id,"attempt":att,"at":clock}));
            }
            "sweep" => {
                clock = s(cmd, "now")?.to_string();
                for (id, r) in &mut resv {
                    if r.3 > clock || !matches!(r.1.as_str(), "held" | "dispatching") {
                        continue;
                    }
                    let is_held = r.1 == "held";
                    let next = if is_held {
                        "expired"
                    } else {
                        "pending_reconciliation"
                    };
                    if is_held {
                        held -= r.0;
                    }
                    (r.1, r.4, r.5) = (next.into(), r.4 + 1, r.5 + 1);
                    events.push(json!({"type":format!("reservation.{next}"),"reservation_id":id,"amount":r.0.to_string(),"at":clock}));
                }
                results.push(json!("succeeded"));
            }
            "switch_plan" => {
                let (target, limit, exp) = (
                    s(cmd, "target_plan")?,
                    u(&cmd["new_limit_minor"])?,
                    i(cmd, "expected_epoch")?,
                );
                if exp != epoch || limit < committed {
                    let code = if exp != epoch {
                        "STALE_POLICY_EPOCH"
                    } else {
                        "LIMIT_BELOW_COMMITTED"
                    };
                    reject(&mut results, &mut errors, code);
                    continue;
                }
                (epoch, plan, granted) = (epoch + 1, target.into(), limit);
                results.push(json!("succeeded"));
                events.push(json!({"type":"assignment.plan_switched","plan":target,"policy_epoch":epoch,"at":clock}));
            }
            other => bail!("unknown op: {other}"),
        }
    }
    let rm: Map<String, Json> = resv
        .into_iter()
        .map(|(id, r)| {
            (
                id,
                json!({"amount":r.0.to_string(),"state":r.1,"attempt":r.2,"lease_until":r.3,"state_version":r.4,"fence":r.5}),
            )
        })
        .collect();
    let out = json!({"state":{"active_plan":plan,"policy_epoch":epoch,"granted":granted.to_string(),"held":held.to_string(),"used":used.to_string(),"expired":expired.to_string(),"frozen":frozen.to_string(),"reservations":rm},"results":results,"events":events,"errors":errors});
    Ok(serde_json_canonicalizer::to_string(&out)?)
}

pub fn encode_prefixed_ulid(entity: &str, uuid: &str) -> Result<String> {
    let prefix = ENTITY_PREFIXES
        .iter()
        .find(|(k, _)| *k == entity)
        .context("entity")?
        .1;
    let b = uuid.as_bytes();
    let ok = |(k, c): (usize, &u8)| {
        if matches!(k, 8 | 13 | 18 | 23) {
            *c == b'-'
        } else {
            c.is_ascii_hexdigit()
        }
    };
    ensure!(b.len() == 36 && b.iter().enumerate().all(ok), "invalid uuid");
    let raw = hex::decode(uuid.replace('-', ""))?;
    let mut val = u128::from_be_bytes(raw.try_into().map_err(|_| anyhow::anyhow!("16 bytes"))?);
    let mut chars = [0u8; 26];
    for c in chars.iter_mut().rev() {
        *c = CROCKFORD[(val & 31) as usize];
        val >>= 5;
    }
    Ok(format!("{prefix}{}", std::str::from_utf8(&chars)?))
}

pub fn decode_prefixed_ulid(prefix: &str, ulid: &str) -> Result<String> {
    let body = ulid.strip_prefix(prefix).context("prefix")?;
    ensure!(body.len() == 26, "invalid ulid length");
    let mut dec = 0u128;
    for (idx, ch) in body.bytes().enumerate() {
        let digit = CROCKFORD
            .iter()
            .position(|&c| c == ch)
            .context("invalid crockford base32 character")? as u128;
        if idx == 0 {
            ensure!(digit <= 7, "ulid overflow");
        }
        dec = (dec << 5) | digit;
    }
    let h = hex::encode(dec.to_be_bytes());
    let (a, b, c, d, e) = (&h[..8], &h[8..12], &h[12..16], &h[16..20], &h[20..]);
    Ok(format!("{a}-{b}-{c}-{d}-{e}"))
}

pub fn run_bridge(entity: &str, uuid: &str) -> Result<String> {
    let prefix = ENTITY_PREFIXES
        .iter()
        .find(|(k, _)| *k == entity)
        .context("entity")?
        .1;
    let ulid = encode_prefixed_ulid(entity, uuid)?;
    let decoded = decode_prefixed_ulid(prefix, &ulid)?;
    let out = json!({"ulid": ulid, "uuid": decoded});
    Ok(serde_json_canonicalizer::to_string(&out)?)
}

pub fn verify_manifest(manifest_path: &Path, sql_dir: &Path) -> Result<usize> {
    let raw = std::fs::read_to_string(manifest_path)
        .with_context(|| format!("read {}", manifest_path.display()))?;
    let manifest: Json = serde_json::from_str(&raw).context("parse manifest json")?;
    let obj = manifest.as_object().context("manifest must be object")?;
    ensure!(obj.len() == 9, "manifest must contain exactly 9 keys");
    ensure!(s(&manifest, "format")? == "paritone-migrations.v1", "unexpected format");
    ensure!(s(&manifest, "dialect")? == "pg19", "unexpected dialect");
    let migrations = manifest["migrations"]
        .as_array()
        .context("migrations must be array")?;
    ensure!(!migrations.is_empty(), "migrations cannot be empty");

    let mut last_version = 0i64;
    for entry in migrations {
        let version = i(entry, "version")?;
        ensure!(version > last_version, "migration versions must strictly increase");
        last_version = version;
        let file = s(entry, "file")?;
        let expected_sha = s(entry, "sha256")?;
        let sql_path = sql_dir.join(file);
        let bytes = std::fs::read(&sql_path)
            .with_context(|| format!("read {}", sql_path.display()))?;
        ensure!(!bytes.is_empty(), "migration {} is empty", file);
        let actual_sha = hex::encode(Sha256::digest(&bytes));
        ensure!(
            actual_sha == expected_sha,
            "sha256 mismatch for {}: expected {}, got {}",
            file,
            expected_sha,
            actual_sha
        );
    }
    Ok(migrations.len())
}

#[cfg(test)]
mod tests {
    use super::*;
    use std::path::PathBuf;

    fn repo_root() -> PathBuf {
        PathBuf::from(env!("CARGO_MANIFEST_DIR"))
            .join("../..")
            .canonicalize()
            .expect("repo root")
    }

    #[test]
    fn behavior_vectors_match_golden_canonical_json() {
        let root = repo_root();
        for name in ["reserve", "replay_idempotent", "expire", "plan_switch"] {
            let path = root.join(format!("spec/v1/behavior/{name}.json"));
            let sc: Json = serde_json::from_slice(&std::fs::read(&path).unwrap()).unwrap();
            let golden = serde_json_canonicalizer::to_string(&json!({
                "state": sc["expectedNormalizedState"],
                "results": sc["expectedResults"],
                "events": sc["expectedEvents"],
                "errors": sc["expectedErrorCodes"],
            }))
            .unwrap();
            let actual = run_behavior(&path).unwrap();
            assert_eq!(actual, golden, "mismatch on vector {name}");
        }
    }

    #[test]
    fn uuid_bridge_round_trips_and_rejects_invalid_inputs() {
        for (entity, uuid, ulid) in [
            ("tenant", "00000000-0000-0000-0000-000000000000", "ten_00000000000000000000000000"),
            ("reservation", "ffffffff-ffff-ffff-ffff-ffffffffffff", "ail_7ZZZZZZZZZZZZZZZZZZZZZZZZZ"),
            ("payer", "018f0000-0000-7000-8000-00000000001f", "pyr_01HW000000E00800000000000Z"),
        ] {
            let out: Json = serde_json::from_str(&run_bridge(entity, uuid).unwrap()).unwrap();
            assert_eq!(out["ulid"], ulid);
            assert_eq!(out["uuid"], uuid);
        }
        assert!(run_bridge("payer", "018f000000007000800000000000001f").is_err());
        assert!(run_bridge("unknown_entity", "018f0000-0000-7000-8000-00000000001f").is_err());
        assert!(decode_prefixed_ulid("ten_", "ten_80000000000000000000000000").is_err());
    }

    #[test]
    fn verify_manifest_validates_all_pg19_migrations() {
        let root = repo_root();
        let count = verify_manifest(
            &root.join("migrations/manifest.json"),
            &root.join("migrations/pg19"),
        )
        .unwrap();
        assert_eq!(count, 5);
    }
}
