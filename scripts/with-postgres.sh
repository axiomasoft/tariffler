#!/usr/bin/env bash
set -euo pipefail

unset DB_URL

if [[ -v DB_CONNECTION || -v DB_HOST || -v DB_PORT || -v DB_DATABASE || -v DB_USERNAME || -v DB_PASSWORD ]]; then
    if [[ ${DB_CONNECTION:-} != pgsql || -z ${DB_HOST:-} || -z ${DB_PORT:-} || -z ${DB_DATABASE:-} || -z ${DB_USERNAME:-} || ! -v DB_PASSWORD ]]; then
        echo 'Provide DB_CONNECTION=pgsql and all PostgreSQL DB_* settings.' >&2
        exit 1
    fi
    exec "$@"
fi

export DB_CONNECTION=pgsql DB_HOST=127.0.0.1
export DB_DATABASE=tariffler_test DB_USERNAME=tariffler DB_PASSWORD=tariffler_ci
if [[ ! -v DOCKER_HOST && ! -v DOCKER_CONTEXT && ! -S /var/run/docker.sock &&
    -n ${XDG_RUNTIME_DIR:-} && -S $XDG_RUNTIME_DIR/docker.sock &&
    $(docker context show) == default ]]; then
    export DOCKER_HOST="unix://$XDG_RUNTIME_DIR/docker.sock"
fi
container=$(docker run --detach --rm --publish "$DB_HOST::5432" \
    --env POSTGRES_DB="$DB_DATABASE" --env POSTGRES_USER="$DB_USERNAME" \
    --env POSTGRES_PASSWORD="$DB_PASSWORD" postgres:16-alpine)
trap 'docker stop "$container" >/dev/null' EXIT
binding=$(docker port "$container" 5432/tcp)
export DB_PORT=${binding##*:}

for ((attempt = 0; attempt < 30; attempt++)); do
    if docker exec "$container" pg_isready -h 127.0.0.1 -U "$DB_USERNAME" -d "$DB_DATABASE" >/dev/null; then
        "$@"
        exit
    fi
    sleep 1
done

docker logs "$container" >&2
exit 1
