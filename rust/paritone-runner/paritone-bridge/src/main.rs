#![forbid(unsafe_code)]

use anyhow::{Context, Result, bail, ensure};
use axioma_core::PrefixedUlid;
use axioma_paritone_migrate::Plan;
use serde_json::{Value as Json, json};
use sqlx::{Connection, PgConnection, query_scalar};
use std::path::Path;
use tariffler_paritone_runner::{run_behavior, run_bridge};

#[tokio::main]
async fn main() -> Result<()> {
    let a: Vec<String> = std::env::args().collect();
    match a.get(1).map(String::as_str) {
        Some("migrate") => {
            ensure!(a.len() == 5);
            let plan = Plan::load(&std::fs::read_to_string(&a[2])?, Path::new(&a[3]))?;
            let applied = plan.apply_pg(&a[4]).await?;
            let mut db = PgConnection::connect(&a[4]).await?;
            let ver: i32 = query_scalar("SELECT current_setting('server_version_num')::int")
                .fetch_one(&mut db)
                .await?;
            ensure!(ver >= 190000);
            let fp: String = query_scalar("SELECT ax_schema_fingerprint('public', ARRAY['trf_'])")
                .fetch_one(&mut db)
                .await?;
            let out = json!({"applied": applied, "fingerprint": fp, "server_version_num": ver});
            println!("{}", serde_json_canonicalizer::to_string(&out)?);
        }
        Some("behavior") => println!("{}", run_behavior(Path::new(a.get(2).context("path")?))?),
        Some("bridge") => {
            let out = run_bridge(a.get(2).context("entity")?, a.get(3).context("uuid")?)?;
            let parsed: Json = serde_json::from_str(&out)?;
            let ulid = parsed["ulid"].as_str().context("ulid")?;
            PrefixedUlid::parse(ulid).map_err(|e| anyhow::anyhow!("{e}"))?;
            println!("{out}");
        }
        _ => bail!("usage: tariffler-paritone-bridge <migrate|behavior|bridge> ..."),
    }
    Ok(())
}
