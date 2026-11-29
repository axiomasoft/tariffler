#!/usr/bin/env bash
set -euo pipefail

if [[ $# -ne 1 ]]; then
    echo 'Usage: bash scripts/quota-e72.sh REPORT_DIRECTORY' >&2
    exit 2
fi

mkdir -p -- "$1"
report_directory=$(cd -- "$1" && pwd)
export TARIFFLER_E72_RECOVERY_REPORT="$report_directory/recovery.json"
export TARIFFLER_E72_LOAD_REPORT="$report_directory/load.json"

cd -- "$(dirname -- "${BASH_SOURCE[0]}")/.."
exec bash scripts/with-postgres.sh bash -c '
    vendor/bin/phpunit --do-not-cache-result tests/Postgres/QuotaRecoveryPostgresTest.php &&
    vendor/bin/phpunit --do-not-cache-result tests/Postgres/QuotaHotPoolPostgresTest.php
'
