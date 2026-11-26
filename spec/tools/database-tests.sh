#!/usr/bin/env bash
# Runs the test suite with PdoProcessStore also against MySQL and PostgreSQL, each in a throwaway Docker container.
# Needs Docker. Containers and network are removed afterwards; the PHP image (process-store-php) is kept as a cache.
#
# Usage (from anywhere):  spec/tools/database-tests.sh [PHP version, default 8.3] [phpunit arguments...]
set -euo pipefail

root="$(cd "$(dirname "$0")/../.." && pwd)"
php="${1:-8.3}"
shift || true
run="process-store-$$"

cleanup() {
    docker rm -f "$run-mysql" "$run-pgsql" >/dev/null 2>&1 || true
    docker network rm "$run" >/dev/null 2>&1 || true
}
trap cleanup EXIT

docker build -q -t "process-store-php:$php" - >/dev/null <<DOCKERFILE
FROM php:$php-cli
RUN apt-get update && apt-get install -y --no-install-recommends libpq-dev && rm -rf /var/lib/apt/lists/* \
    && docker-php-ext-install pdo_mysql pdo_pgsql
DOCKERFILE

docker network create "$run" >/dev/null
docker run -d --name "$run-mysql" --network "$run" -e MYSQL_ROOT_PASSWORD=test -e MYSQL_DATABASE=test mysql:8.4 >/dev/null
docker run -d --name "$run-pgsql" --network "$run" -e POSTGRES_PASSWORD=test -e POSTGRES_DB=test postgres:17 >/dev/null

# Both images first start a temporary server without TCP to initialise; wait for the real one.
for _ in $(seq 60); do
    if docker exec "$run-mysql" mysql -h127.0.0.1 -uroot -ptest -e 'SELECT 1' test >/dev/null 2>&1 \
        && docker exec "$run-pgsql" pg_isready -h 127.0.0.1 -U postgres -d test >/dev/null 2>&1; then
        break
    fi
    sleep 2
done

docker run --rm --network "$run" -u "$(id -u):$(id -g)" -v "$root":/app -w /app \
    -e PROCESS_STORE_MYSQL_DSN="mysql:host=$run-mysql;dbname=test;charset=utf8mb4" \
    -e PROCESS_STORE_MYSQL_USER=root -e PROCESS_STORE_MYSQL_PASSWORD=test \
    -e PROCESS_STORE_PGSQL_DSN="pgsql:host=$run-pgsql;dbname=test" \
    -e PROCESS_STORE_PGSQL_USER=postgres -e PROCESS_STORE_PGSQL_PASSWORD=test \
    "process-store-php:$php" php vendor/bin/phpunit "$@"
