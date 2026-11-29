#!/usr/bin/env bash
set -euo pipefail

root=$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)
dist=${TARIFFLER_DIST:-$root/build/dist}
candidate=$(mktemp -d /tmp/tariffler-consumer.XXXXXXXX)
trap 'rm -rf "$candidate"' EXIT
mkdir "$candidate/feed"
cp -- "$dist/packages.json" "$dist/"*.zip "$candidate/feed/"
cmp -- "$dist/packages.json" "$candidate/feed/packages.json"
feed="$candidate/feed"
index="$candidate/composer-packages.json"
php "$root/scripts/verify-dist.php" "$feed" "$index" >/dev/null

export COMPOSER=composer.json COMPOSER_HOME="$candidate/composer"
export COMPOSER_CACHE_DIR="${COMPOSER_CACHE_DIR:-$candidate/cache}"
export COMPOSER_MAX_PARALLEL_HTTP="${COMPOSER_MAX_PARALLEL_HTTP:-1}"
export COMPOSER_PROCESS_TIMEOUT="${COMPOSER_PROCESS_TIMEOUT:-60}"
unset COMPOSER_VENDOR_DIR COMPOSER_NO_DEV

install() {
    php "$root/scripts/verify-dist.php" "$feed" >/dev/null
    local attempt status
    local diagnostics="$PWD/composer-require.stderr"
    for ((attempt = 1; ; attempt++)); do
        status=0
        composer require "$@" --no-interaction --prefer-dist --no-progress 2>"$diagnostics" || status=$?
        cat "$diagnostics" >&2
        printf 'composer require %s -> exit %d\n' "$*" "$status" >&2
        case $status in
            0) return 0 ;;
            100) ;;
            1)
                # A network failure can surface as exit 1 after Composer falls back to Git.
                grep -Eq 'Failed to download .* from dist: curl error (6|7|28|35|52|55|56)([^[:digit:]]|$)' "$diagnostics" || return "$status"
                ;;
            *) return "$status" ;;
        esac
        if (( attempt == 4 )); then
            return "$status"
        fi
        printf 'Retrying Composer after a transport failure in %d second(s).\n' "$attempt" >&2
        sleep "$attempt"
        php "$root/scripts/verify-dist.php" "$feed" >/dev/null
    done
}

prove_profile() (
    profile=$1
    workspace="$candidate/$profile"
    mkdir -p "$workspace/bootstrap/cache"
    cp "$root/resources/distribution/core/composer.json" "$workspace/"
    cp "$root/tests/Consumer/"{ArchiveApplication,QuotaSandbox,prove-installation}.php "$workspace/"
    cd "$workspace"
    composer config repositories.tariffler-dist composer "$index"
    core=axiomasoft/tariffler:0.1.0
    quotas=axiomasoft/tariffler-quotas:0.1.0
    sponsorship=axiomasoft/tariffler-sponsorship:0.1.0
    meter=tariffler-example/tariffler-external-meter
    case $profile in
        core|dev-testkit)
            cp "$root/resources/distribution/core/prove.php" .
            if [[ $profile == dev-testkit ]]; then
                composer require "$core" --no-update --no-interaction
                install --dev axiomasoft/tariffler-testkit:0.1.0
            else
                install --update-no-dev "$core"
            fi
            ;;
        core+sponsorship)
            cp "$root/resources/distribution/sponsorship/prove.php" "$root/tests/Consumer/SponsorshipApplication.php" .
            install --update-no-dev "$core" "$sponsorship"
            ;;
        core+quotas|runtime-all)
            cp "$root/resources/distribution/quotas/prove.php" "$root/tests/Consumer/"{QuotaFixture,QuotaScenarios}.php .
            cp "$root/packages/quotas/tests/Delivery/s12-evidence.json" e34-receipt.json
            requirements=("$core" "$quotas")
            if [[ $profile == runtime-all ]]; then
                requirements+=("$sponsorship")
                cp "$root/packages/sponsorship/tests/Coverage/expected-decisions.json" e23-receipt.json
            fi
            install --update-no-dev "${requirements[@]}"
            ;;
        external-meter)
            cp "$root/tests/Consumer/"{QuotaFixture,ExternalMeterUpgrade}.php .
            install --update-no-dev "$core" "$quotas" "$meter:1.0.0"
            ;;
    esac

    TARIFFLER_COMPOSER_VERSION=$(composer --version --no-ansi | awk '/^Composer version / {print $3}')
    export TARIFFLER_COMPOSER_VERSION
    test -n "$TARIFFLER_COMPOSER_VERSION"
    if [[ $profile == external-meter ]]; then
        schema="quota_consumer_$(php -r 'echo bin2hex(random_bytes(8));')"
        php prove-installation.php "$profile" "$feed" before "$schema"
        trap 'php prove-installation.php "$profile" "$feed" cleanup "$schema"' EXIT
        install --update-no-dev "$meter:2.0.0"
        if php prove-installation.php "$profile" "$feed" retire "$schema" >retirement.log 2>&1 ||
            ! grep -Fq 'Cannot retire meter@1 while its snapshots are retained.' retirement.log; then
            cat retirement.log >&2
            return 1
        fi
        php prove-installation.php "$profile" "$feed" after "$schema"
        trap - EXIT
    else
        php prove-installation.php "$profile" "$feed"
    fi
    cat row.json
)

case ${1:-all} in
    all) profiles=(core core+sponsorship core+quotas runtime-all external-meter dev-testkit) ;;
    core|core+sponsorship|core+quotas|runtime-all|external-meter|dev-testkit) profiles=("$1") ;;
    sponsorship) profiles=(core+sponsorship) ;;
    quotas) profiles=(core+quotas) ;;
    sponsored-quotas) profiles=(runtime-all) ;;
    *) printf 'Unknown consumer profile: %s\n' "$1" >&2; exit 2 ;;
esac
for profile in "${profiles[@]}"; do
    prove_profile "$profile"
done
if [[ -n ${TARIFFLER_CONSUMER_REPORT:-} ]]; then
    python3 -c 'import json, sys; print(json.dumps([json.load(open(path)) for path in sys.argv[1:]], indent=2))' \
        "$candidate/"*/row.json >"$TARIFFLER_CONSUMER_REPORT"
fi
