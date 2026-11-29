# Candidate feed

`composer ci:build-dist` writes the archives and versioned index to `build/dist`. Set `TARIFFLER_DIST` to select another directory. The package and migration inventory for the build lives in this directory's `packages.json`. The generated index records the source commit and a SHA-256 digest for each ZIP.

The entire output directory can be moved before installation. Verify the moved files and materialize a Composer-compatible index at a new location:

```sh
php scripts/verify-dist.php /tmp/relocated-feed /tmp/consumer-packages.json
```

Use that output file as the URL of a `composer` repository. The verifier compares each ZIP with the SHA-256 and embedded bytes in the candidate index, then writes the SHA-1 values required by Composer's downloader.

`composer ci:consumer` runs six independent Laravel installations with the current PHP runtime. Set `TARIFFLER_CONSUMER_REPORT` to collect the results in a JSON file. The CI jobs run PHP 8.4 and 8.5 against the same archive artifact and publish the combined 12-cell table in the job summary.

## E7.3 candidate evidence

Run **Tariffler CI** with the `all` suite on the integrated commit. The gate produces `tariffler-candidate-<attempt>` after the full CI succeeds. Download the bundle from that run and record its run ID with the candidate commit. `candidate.md` gives the S1–S12 and profile decisions, `consumer-matrix.md` gives the E7.1 installs and per-ZIP hashes, and `postgres-evidence.json` gives the PostgreSQL test cases and E7.2 restore/replay receipt. `dist_sha256` is the SHA-256 of the original E7.1 `packages.json`, which embeds and checksums each ZIP. The gate checks both consumer runtimes against that digest and the clean candidate HEAD, and checks the recovery receipt against the same commit and CI run.

For local reproduction use a clean checkout of the candidate SHA and a PostgreSQL test instance. Rebuild with CI's archive timestamp, or use the feed downloaded from the candidate run. Keep one feed for both PHP runtimes.

```sh
evidence_dir=$(mktemp -d)
export TARIFFLER_DIST="$evidence_dir/dist"
export SOURCE_DATE_EPOCH="$(git show -s --format=%ct HEAD)"
composer ci:build-dist
php scripts/verify-dist.php "$TARIFFLER_DIST"
sha256sum "$TARIFFLER_DIST/packages.json"
TARIFFLER_CONSUMER_REPORT="$evidence_dir/consumer-$(php -r 'echo PHP_MAJOR_VERSION.".".PHP_MINOR_VERSION;').json" composer ci:consumer
bash scripts/quota-e72.sh "$evidence_dir/e72"
```

Run the consumer command under PHP 8.4 and 8.5 against the same `TARIFFLER_DIST`. Compare the feed digest with the candidate report. The restore drill uses the same E7.2 fixture on the candidate SHA and creates fresh PostgreSQL dumps. Compare the frontiers, effect counts and refusals with the candidate receipt. Dump hashes identify the archives of each individual drill. See [the E7.2 runbook](../../scripts/quota-e72.md) for PostgreSQL setup and load parameters.

Tariffler's second/fixed package evidence covers the second quantity and the independent fixed acceptance occurrence. The financial owners qualify the end-to-end adapter under E5.2. The paid token pilot requires E5.4, and each Edufy wave requires its own E6 evidence and switch owner. Primary Astra review applies to the integrated candidate SHA. A new SHA requires a new full CI run and primary review. The release owner decides whether to publish and controls tagging and visibility. Edufy owns live switches.
