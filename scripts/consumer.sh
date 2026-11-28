#!/usr/bin/env bash
set -euo pipefail

root=$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)
candidate=$(mktemp -d /tmp/tariffler-consumer.XXXXXXXX)
trap 'rm -rf "$candidate"' EXIT

if [[ ! -v TARIFFLER_DIST ]]; then
    TARIFFLER_DIST="$candidate/dist" php "$root/scripts/build-dist.php"
fi

php "$root/scripts/localize-feed.php" "${TARIFFLER_DIST-$candidate/dist}" "$candidate/packages.json"
cp "$root/resources/distribution/core/"{composer.json,prove.php} "$candidate/"
mkdir -p "$candidate/bootstrap/cache"
cd "$candidate"

COMPOSER=composer.json composer install --no-dev --no-interaction --prefer-dist --no-progress
php prove.php
