#!/usr/bin/env bash
set -euo pipefail

root=$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)
candidate=$(mktemp -d /tmp/tariffler-consumer.XXXXXXXX)
server=
trap 'if [[ -n $server ]]; then kill "$server" 2>/dev/null || true; fi; rm -rf "$candidate"' EXIT

if [[ ! -v TARIFFLER_DIST ]]; then
    TARIFFLER_DIST="$candidate/dist" php "$root/scripts/build-dist.php"
fi

dist=${TARIFFLER_DIST-$candidate/dist}
mkdir "$candidate/feed" "$candidate/received"
cp -- "$dist/packages.json" "$dist"/tariffler-*.zip "$candidate/feed/"

python3 -u -m http.server 0 --bind 127.0.0.1 --directory "$candidate/feed" >"$candidate/http.log" 2>&1 &
server=$!
port=
for ((attempt = 0; attempt < 50; attempt++)); do
    if [[ -s $candidate/http.log ]] && read -r line <"$candidate/http.log" &&
        [[ $line =~ Serving\ HTTP\ on\ 127\.0\.0\.1\ port\ ([0-9]+) ]]; then
        port=${BASH_REMATCH[1]}
        break
    fi
    sleep 0.1
done
if [[ -z $port ]]; then
    cat "$candidate/http.log" >&2
    exit 1
fi

feed="http://127.0.0.1:$port"
for file in "$candidate/feed/"*; do
    name=${file##*/}
    curl --noproxy 127.0.0.1 --fail --silent --show-error "$feed/$name" --output "$candidate/received/$name"
done
cmp -- "$dist/packages.json" "$candidate/received/packages.json"
index=$(php "$root/scripts/verify-dist.php" "$candidate/received")
sha256sum "$candidate/received"/tariffler-*.zip

prove_profile() (
    profile=$1
    shift
    workspace="$candidate/$profile"
    mkdir -p "$workspace/bootstrap/cache"
    if [[ $profile == quotas || $profile == sponsored-quotas ]]; then
        cp "$root/resources/distribution/core/composer.json" "$workspace/"
        cp "$root/resources/distribution/quotas/prove.php" "$workspace/"
        cp "$root/tests/Consumer/"{QuotaFixture,QuotaSandbox,QuotaScenarios}.php "$workspace/"
        cp -R "$root/packages/testkit/src" "$workspace/fixture-testkit"
        cp "$root/packages/quotas/tests/Delivery/s12-evidence.json" "$workspace/e34-receipt.json"
        if [[ $profile == sponsored-quotas ]]; then
            cp "$root/packages/sponsorship/tests/Coverage/expected-decisions.json" "$workspace/e23-receipt.json"
        fi
    else
        cp "$root/resources/distribution/$profile/"{composer.json,prove.php} "$workspace/"
    fi
    if [[ $profile == sponsorship ]]; then
        cp "$root/tests/Consumer/SponsorshipApplication.php" "$workspace/"
    fi
    cd "$workspace"

    export COMPOSER=composer.json COMPOSER_HOME="$candidate/composer" COMPOSER_CACHE_DIR="${COMPOSER_CACHE_DIR:-$candidate/cache}"
    composer config repositories.tariffler-dist composer "$index"
    require=(composer require "$@" --update-no-dev --no-interaction --prefer-dist --no-progress)
    for ((attempt = 1; ; attempt++)); do
        status=0
        "${require[@]}" || status=$?
        printf '%s -> exit %d\n' "${require[*]}" "$status"
        if (( status == 0 )); then
            break
        fi
        # Composer reports transport failures with exit 100.
        if (( status != 100 || attempt == 4 )); then
            exit "$status"
        fi
        printf 'Retrying Composer after a transport failure in %d second(s).\n' "$attempt" >&2
        sleep "$attempt"
        php "$root/scripts/verify-dist.php" "$candidate/received" >/dev/null
    done
    php prove.php "$profile"
)

case ${1:-all} in
    core) prove_profile core axiomasoft/tariffler:0.1.0 ;;
    quotas) prove_profile quotas axiomasoft/tariffler:0.1.0 axiomasoft/tariffler-quotas:0.1.0 ;;
    sponsored-quotas) prove_profile sponsored-quotas axiomasoft/tariffler:0.1.0 axiomasoft/tariffler-sponsorship:0.1.0 axiomasoft/tariffler-quotas:0.1.0 ;;
    sponsorship) prove_profile sponsorship axiomasoft/tariffler-sponsorship:0.1.0 ;;
    all)
        prove_profile core axiomasoft/tariffler:0.1.0
        prove_profile quotas axiomasoft/tariffler:0.1.0 axiomasoft/tariffler-quotas:0.1.0
        prove_profile sponsorship axiomasoft/tariffler-sponsorship:0.1.0
        prove_profile sponsored-quotas axiomasoft/tariffler:0.1.0 axiomasoft/tariffler-sponsorship:0.1.0 axiomasoft/tariffler-quotas:0.1.0
        ;;
    *) printf 'Unknown consumer profile: %s\n' "$1" >&2; exit 2 ;;
esac
