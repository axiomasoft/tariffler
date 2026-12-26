#!/usr/bin/env bash
set -euo pipefail

unset DB_URL

php -r 'if (PHP_VERSION_ID < 80400) { fwrite(STDERR, "PostgreSQL CI requires PHP 8.4+.\n"); exit(1); }'

check_server() {
    # shellcheck disable=SC2016
    php -r '
        $dsn = sprintf("pgsql:host=%s;port=%s;dbname=%s", getenv("DB_HOST"), getenv("DB_PORT"), getenv("DB_DATABASE"));
        $db = new PDO($dsn, getenv("DB_USERNAME"), getenv("DB_PASSWORD"));
        if ((int) $db->query("SHOW server_version_num")->fetchColumn() < 190000) {
            fwrite(STDERR, "PostgreSQL CI requires PostgreSQL 19+.\n");
            exit(1);
        }'
}

if [[ -v DB_CONNECTION || -v DB_HOST || -v DB_PORT || -v DB_DATABASE || -v DB_USERNAME || -v DB_PASSWORD ]]; then
    if [[ ${DB_CONNECTION:-} != pgsql || -z ${DB_HOST:-} || -z ${DB_PORT:-} || -z ${DB_DATABASE:-} || -z ${DB_USERNAME:-} || ! -v DB_PASSWORD ]]; then
        echo 'Provide DB_CONNECTION=pgsql and all PostgreSQL DB_* settings.' >&2
        exit 1
    fi
    check_server
    exec "$@"
fi

export DB_CONNECTION=pgsql DB_HOST=127.0.0.1
export DB_DATABASE=tariffler_test DB_USERNAME=tariffler DB_PASSWORD=tariffler_ci
if [[ ! -v DOCKER_HOST && ! -v DOCKER_CONTEXT && ! -S /var/run/docker.sock &&
    -n ${XDG_RUNTIME_DIR:-} && -S $XDG_RUNTIME_DIR/docker.sock &&
    $(docker context show) == default ]]; then
    export DOCKER_HOST="unix://$XDG_RUNTIME_DIR/docker.sock"
fi
PG_IMAGE=${PG_IMAGE:-postgres:19-alpine}
labels=()
if [[ -n ${AIRESTO_SUPERVISOR_STATE_DIR:-} ]]; then
    labels=(
        --label airesto.supervisor=1
        --label "airesto.state_dir=$AIRESTO_SUPERVISOR_STATE_DIR"
        --label "airesto.slot=${AIRESTO_SLOT:-}"
        --label "airesto.run_id=${AIRESTO_RUN_ID:-}"
        --label "airesto.job_id=${AIRESTO_JOB_ID:-}"
    )
fi
container=$(docker run --detach --rm "${labels[@]}" --publish "$DB_HOST::5432" \
    --tmpfs /var/lib/postgresql:rw,size=1g \
    --env POSTGRES_DB="$DB_DATABASE" --env POSTGRES_USER="$DB_USERNAME" \
    --env POSTGRES_PASSWORD="$DB_PASSWORD" "$PG_IMAGE" \
    -c max_connections=300 -c fsync=off -c synchronous_commit=off -c full_page_writes=off)
trap 'docker stop "$container" >/dev/null' EXIT
binding=$(docker port "$container" 5432/tcp)
DB_PORT="${binding##*:}"
export DB_PORT TARIFFLER_PG_CONTAINER="$container"

for ((attempt = 0; attempt < 30; attempt++)); do
    if docker exec "$container" pg_isready -h 127.0.0.1 -U "$DB_USERNAME" -d "$DB_DATABASE" >/dev/null; then
        check_server
        docker exec "$container" psql -v ON_ERROR_STOP=1 -U "$DB_USERNAME" -d "$DB_DATABASE" \
            -c "DO \$\$ BEGIN IF NOT EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'ax_migrator') THEN CREATE ROLE ax_migrator LOGIN SUPERUSER PASSWORD '$DB_PASSWORD'; END IF; END \$\$" >/dev/null
        export PARITONE_MIGRATOR_USER=ax_migrator PARITONE_MIGRATOR_PASSWORD="$DB_PASSWORD"
        "$@"
        exit
    fi
    sleep 1
done

docker logs "$container" >&2
exit 1
