#![forbid(unsafe_code)]

use anyhow::{Context, Result, bail, ensure};
use std::path::Path;
use tariffler_paritone_runner::{run_behavior, run_bridge, verify_manifest};

fn main() -> Result<()> {
    let a: Vec<String> = std::env::args().collect();
    match a.get(1).map(String::as_str) {
        Some("behavior") => println!("{}", run_behavior(Path::new(a.get(2).context("path")?))?),
        Some("bridge") => println!(
            "{}",
            run_bridge(a.get(2).context("entity")?, a.get(3).context("uuid")?)?
        ),
        Some("verify-manifest") => {
            ensure!(a.len() == 4, "usage: verify-manifest <manifest.json> <sql-dir>");
            let count = verify_manifest(Path::new(&a[2]), Path::new(&a[3]))?;
            println!("{{\"verified\":{count}}}");
        }
        _ => bail!("usage: tariffler-paritone-runner <behavior|bridge|verify-manifest> ..."),
    }
    Ok(())
}
