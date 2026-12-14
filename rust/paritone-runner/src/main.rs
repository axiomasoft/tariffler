#![forbid(unsafe_code)]

use anyhow::{Context, Result, bail, ensure};
use axioma_core::PrefixedUlid;
use axioma_paritone_migrate::Plan;
use serde_json::{Map, Value as Json, json};
use sqlx::{Connection, PgConnection, query_scalar};
use std::collections::BTreeMap;
use std::path::Path;

const CROCKFORD: &[u8; 32] = b"0123456789ABCDEFGHJKMNPQRSTVWXYZ";

struct Res {
    amount: u128,
    state: String,
    attempt: Option<String>,
    lease_until: String,
    ver: i64,
    fence: i64,
}

fn parse_u128(v: &Json) -> Result<u128> {
    let s = v.as_str().context("integer string")?;
    ensure!(s == "0" || (!s.starts_with('0') && s.bytes().all(|b| b.is_ascii_digit())));
    Ok(s.parse()?)
}

fn add_seconds_utc(iso: &str, secs: i64) -> Result<String> {
    ensure!(iso.len() == 20 && iso.ends_with('Z'));
    let total = iso[11..13].parse::<i64>()? * 3600
        + iso[14..16].parse::<i64>()? * 60
        + iso[17..19].parse::<i64>()?
        + secs;
    ensure!((0..86400).contains(&total));
    Ok(format!(
        "{}T{:02}:{:02}:{:02}Z",
        &iso[0..10],
        total / 3600,
        (total % 3600) / 60,
        total % 60
    ))
}

fn reject(results: &mut Vec<Json>, errors: &mut Vec<Json>, code: &str) {
    results.push(json!("reject"));
    errors.push(json!(code));
}

fn run_behavior(path: &Path) -> Result<String> {
    let sc: Json = serde_json::from_slice(&std::fs::read(path)?)?;
    let (mut clock, seed, init) = (
        sc["clock"].as_str().context("clock")?.to_string(),
        sc["id_seed"].as_str().context("seed")?,
        &sc["initialState"],
    );
    let mut plan = init["active_plan"].as_str().context("plan")?.to_string();
    let mut epoch = init["policy_epoch"].as_i64().context("epoch")?;
    let (mut granted, mut held) = (parse_u128(&init["granted"])?, parse_u128(&init["held"])?);
    let (used, expired, frozen) = (
        parse_u128(&init["used"])?,
        parse_u128(&init["expired"])?,
        parse_u128(&init["frozen"])?,
    );
    let (mut resv, mut journal) = (
        BTreeMap::<String, Res>::new(),
        BTreeMap::<String, String>::new(),
    );
    let (mut results, mut events, mut errors, mut seq) = (vec![], vec![], vec![], 0u64);

    for cmd in sc["commands"].as_array().context("commands")? {
        let committed = held + used + expired + frozen;
        match cmd["op"].as_str().context("op")? {
            "reserve" => {
                let (k, d, amt) = (
                    cmd["op_key"].as_str().context("op_key")?,
                    cmd["digest"].as_str().context("digest")?,
                    parse_u128(&cmd["amount"])?,
                );
                let ls = cmd
                    .get("lease_seconds")
                    .and_then(Json::as_i64)
                    .unwrap_or(30);
                if let Some(prev) = journal.get(k) {
                    if prev == d {
                        results.push(json!("noop"));
                    } else {
                        reject(&mut results, &mut errors, "IDEMPOTENCY_CONFLICT");
                    }
                    continue;
                }
                if amt == 0 || amt > granted.saturating_sub(committed) {
                    reject(
                        &mut results,
                        &mut errors,
                        if amt == 0 {
                            "INVALID_AMOUNT"
                        } else {
                            "INSUFFICIENT_QUOTA"
                        },
                    );
                    continue;
                }
                seq += 1;
                let (id, until) = (format!("{seed}-{seq}"), add_seconds_utc(&clock, ls)?);
                held += amt;
                resv.insert(
                    id.clone(),
                    Res {
                        amount: amt,
                        state: "held".into(),
                        attempt: None,
                        lease_until: until,
                        ver: 1,
                        fence: 1,
                    },
                );
                journal.insert(k.into(), d.into());
                results.push(json!("succeeded"));
                events.push(json!({"type":"reservation.held","reservation_id":id,"amount":amt.to_string(),"at":clock}));
            }
            "dispatch" => {
                let (id, att, ver, fence) = (
                    cmd["reservation_id"].as_str().context("id")?,
                    cmd["attempt"].as_str().context("att")?,
                    cmd["expected_state_version"].as_i64().context("ver")?,
                    cmd["expected_fence"].as_i64().context("fence")?,
                );
                let Some(r) = resv.get_mut(id) else {
                    reject(&mut results, &mut errors, "RESERVATION_NOT_FOUND");
                    continue;
                };
                if r.state != "held" || r.ver != ver || r.fence != fence {
                    reject(&mut results, &mut errors, "CAS_CONFLICT");
                    continue;
                }
                (r.state, r.attempt, r.ver, r.fence) = (
                    "dispatching".into(),
                    Some(att.into()),
                    r.ver + 1,
                    r.fence + 1,
                );
                results.push(json!("succeeded"));
                events.push(json!({"type":"reservation.dispatching","reservation_id":id,"attempt":att,"at":clock}));
            }
            "sweep" => {
                clock = cmd["now"].as_str().context("now")?.to_string();
                for (id, r) in &mut resv {
                    if r.lease_until > clock || !matches!(r.state.as_str(), "held" | "dispatching")
                    {
                        continue;
                    }
                    let is_held = r.state == "held";
                    let next = if is_held {
                        "expired"
                    } else {
                        "pending_reconciliation"
                    };
                    if is_held {
                        held -= r.amount;
                    }
                    (r.state, r.ver, r.fence) = (next.into(), r.ver + 1, r.fence + 1);
                    events.push(json!({"type":format!("reservation.{next}"),"reservation_id":id,"amount":r.amount.to_string(),"at":clock}));
                }
                results.push(json!("succeeded"));
            }
            "switch_plan" => {
                let (target, limit, exp) = (
                    cmd["target_plan"].as_str().context("target")?,
                    parse_u128(&cmd["new_limit_minor"])?,
                    cmd["expected_epoch"].as_i64().context("exp")?,
                );
                if exp != epoch || limit < committed {
                    reject(
                        &mut results,
                        &mut errors,
                        if exp != epoch {
                            "STALE_POLICY_EPOCH"
                        } else {
                            "LIMIT_BELOW_COMMITTED"
                        },
                    );
                    continue;
                }
                (epoch, plan, granted) = (epoch + 1, target.into(), limit);
                results.push(json!("succeeded"));
                events.push(json!({"type":"assignment.plan_switched","plan":target,"policy_epoch":epoch,"at":clock}));
            }
            other => bail!("unknown op: {other}"),
        }
    }
    let mut rm = Map::new();
    for (id, r) in resv {
        rm.insert(id, json!({"amount":r.amount.to_string(),"state":r.state,"attempt":r.attempt,"lease_until":r.lease_until,"state_version":r.ver,"fence":r.fence}));
    }
    let out = json!({"state":{"active_plan":plan,"policy_epoch":epoch,"granted":granted.to_string(),"held":held.to_string(),"used":used.to_string(),"expired":expired.to_string(),"frozen":frozen.to_string(),"reservations":rm},"results":results,"events":events,"errors":errors});
    Ok(serde_json_canonicalizer::to_string(&out)?)
}

fn run_bridge(entity: &str, uuid: &str) -> Result<String> {
    let prefix = match entity {
        "tenant" => "ten_",
        "reservation" => "ail_",
        "seat_allocation" => "lse_",
        "consent" => "cns_",
        "payer" => "pyr_",
        "organization" => "org_",
        "user" => "usr_",
        "instance" => "inst_",
        _ => bail!("unknown entity: {entity}"),
    };
    let raw = hex::decode(uuid.replace('-', ""))?;
    let mut val = u128::from_be_bytes(raw.try_into().map_err(|_| anyhow::anyhow!("16 bytes"))?);
    let mut chars = [0u8; 26];
    for c in chars.iter_mut().rev() {
        *c = CROCKFORD[(val & 31) as usize];
        val >>= 5;
    }
    let ulid = format!("{prefix}{}", std::str::from_utf8(&chars)?);
    let parsed = PrefixedUlid::parse(&ulid).map_err(|e| anyhow::anyhow!("{e}"))?;
    let mut dec = 0u128;
    for b in parsed
        .as_str()
        .strip_prefix(prefix)
        .context("prefix")?
        .bytes()
    {
        dec = (dec << 5) | CROCKFORD.iter().position(|&c| c == b).context("c32")? as u128;
    }
    let h = hex::encode(dec.to_be_bytes());
    let round = format!(
        "{}-{}-{}-{}-{}",
        &h[0..8],
        &h[8..12],
        &h[12..16],
        &h[16..20],
        &h[20..32]
    );
    Ok(serde_json_canonicalizer::to_string(
        &json!({"ulid":ulid,"uuid":round}),
    )?)
}

#[tokio::main]
async fn main() -> Result<()> {
    let a: Vec<String> = std::env::args().collect();
    match a.get(1).map(String::as_str) {
        Some("migrate") => {
            ensure!(a.len() == 5);
            let applied = Plan::load(&std::fs::read_to_string(&a[2])?, Path::new(&a[3]))?
                .apply_pg(&a[4])
                .await?;
            let mut db = PgConnection::connect(&a[4]).await?;
            let ver: i32 = query_scalar("SELECT current_setting('server_version_num')::int")
                .fetch_one(&mut db)
                .await?;
            ensure!(ver >= 190000);
            let fp: String = query_scalar("SELECT ax_schema_fingerprint('public', ARRAY['trf_'])")
                .fetch_one(&mut db)
                .await?;
            println!(
                "{}",
                serde_json_canonicalizer::to_string(
                    &json!({"applied":applied,"fingerprint":fp,"server_version_num":ver})
                )?
            );
        }
        Some("behavior") => println!("{}", run_behavior(Path::new(a.get(2).context("path")?))?),
        Some("bridge") => println!(
            "{}",
            run_bridge(a.get(2).context("entity")?, a.get(3).context("uuid")?)?
        ),
        _ => bail!("usage: tariffler-paritone-runner <migrate|behavior|bridge> ..."),
    }
    Ok(())
}
