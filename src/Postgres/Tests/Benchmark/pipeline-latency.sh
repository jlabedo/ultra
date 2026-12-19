#!/bin/sh
# Run from the checkout root. Only disposable containers get an artificial network delay.
set -eu
: "${ULTRA_PHP_IMAGE:?Set ULTRA_PHP_IMAGE to a PHP CLI image with tc (iproute2)}"
network=$(docker network create "ultra-latency-$$")
server=
cleanup() {
    if [ -n "$server" ]; then docker rm -fv "$server" >/dev/null; fi
    docker network rm "$network" >/dev/null
}
trap cleanup EXIT
server=$(docker run -d --network "$network" --network-alias postgres --shm-size 1g \
    -e POSTGRES_DB=ultra_test -e POSTGRES_USER=ultra -e POSTGRES_PASSWORD=ultra postgres:18-alpine)
attempt=0
until docker exec "$server" pg_isready -qh 127.0.0.1 -U ultra -d ultra_test; do
    attempt=$((attempt + 1))
    if [ "$attempt" -ge 60 ]; then
        echo "PostgreSQL did not start in time." >&2
        exit 1
    fi
    sleep 1
done
docker exec "$server" psql -v ON_ERROR_STOP=1 -U ultra -d ultra_test -c '
    SHOW synchronous_commit;
    SHOW fsync;
    CREATE TABLE latency_writes (id text PRIMARY KEY, n bigint NOT NULL);
    INSERT INTO latency_writes SELECT rpad(i::text, 8, $$x$$), 0 FROM generate_series(0, 15) i;'

if [ "$#" -eq 0 ]; then set -- 0 500 2500 10000; fi
for delay do
    case "$delay" in ''|*[!0-9]*) echo "Pass one-way delays in microseconds" >&2; exit 1 ;; esac
    echo "One-way delay $delay us"
    docker exec "$server" psql -v ON_ERROR_STOP=1 -U ultra -d ultra_test -c "UPDATE latency_writes SET n = 0"
    docker run --rm --network "container:$server" --cap-add NET_ADMIN \
        --entrypoint tc "$ULTRA_PHP_IMAGE" qdisc replace dev eth0 root netem delay "${delay}us"
    docker run --rm --network "$network" --cap-add NET_ADMIN --entrypoint sh \
        -v "$PWD:/app:ro" -w /app -e XDEBUG_MODE=off \
        -e ULTRA_TEST_POSTGRES_DSN='ultra-pgsql://ultra:ultra@postgres:5432/ultra_test?sslmode=disable' \
        "$ULTRA_PHP_IMAGE" -ec '
            tc qdisc replace dev eth0 root netem delay "${1}us"
            php src/Postgres/Tests/Benchmark/pipeline-flush.php "$2" latency
            tc -s qdisc show dev eth0
        ' sh "$delay" "${SAMPLES:-24}"
    docker run --rm --network "container:$server" --cap-add NET_ADMIN \
        --entrypoint tc "$ULTRA_PHP_IMAGE" -s qdisc show dev eth0
done
