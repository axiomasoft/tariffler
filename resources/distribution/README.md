# Candidate feed

`composer ci:build-dist` writes the archives and versioned index to `build/dist`. Set `TARIFFLER_DIST` to select another directory. The package and migration inventory for the build lives in this directory's `packages.json`. The generated index records the source commit and a SHA-256 digest for each ZIP.

The entire output directory can be moved before installation. Verify the moved files and materialize a Composer-compatible index at a new location:

```sh
php scripts/verify-dist.php /tmp/relocated-feed /tmp/consumer-packages.json
```

Use that output file as the URL of a `composer` repository. The verifier compares each ZIP with the SHA-256 and embedded bytes in the candidate index, then writes the SHA-1 values required by Composer's downloader.

`composer ci:consumer` runs six independent Laravel installations with the current PHP runtime. Set `TARIFFLER_CONSUMER_REPORT` to collect the results in a JSON file. The CI jobs run PHP 8.4 and 8.5 against the same archive artifact and publish the combined 12-cell table in the job summary.
