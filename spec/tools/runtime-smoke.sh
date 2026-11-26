#!/usr/bin/env bash
# Smoke test under real long-running runtimes: RoadRunner, FrankenPHP (worker mode) and Swoole, each in Docker with one
# worker, serving spec/tools/runtime-smoke/SmokeApp.php; runtime-smoke/check.py asserts on the answers.
# Containers are removed afterwards; the RoadRunner image (process-store-roadrunner) is kept as a cache.
#
# Usage (from anywhere):  spec/tools/runtime-smoke.sh [roadrunner|frankenphp|swoole ...]
set -euo pipefail

root="$(cd "$(dirname "$0")/../.." && pwd)"
smoke="$root/spec/tools/runtime-smoke"
runtimes=("${@:-roadrunner frankenphp swoole}")
read -r -a runtimes <<<"${runtimes[*]}"
failed=0

run() {
    local name="$1" port="$2" mode="$3"; shift 3
    local container="runtime-smoke-$name-$$"
    docker run -d --name "$container" -p "127.0.0.1:$port:8080" -v "$root":/app:ro -v "$smoke":/smoke:ro "$@" >/dev/null
    for _ in $(seq 60); do
        curl -fsS "http://127.0.0.1:$port/info" >/dev/null 2>&1 && break
        sleep 1
    done
    python3 "$smoke/check.py" "http://127.0.0.1:$port" "$name" "$mode" || { failed=1; docker logs --tail 30 "$container"; }
    docker rm -f "$container" >/dev/null
}

for runtime in "${runtimes[@]}"; do
    case "$runtime" in
        roadrunner)
            docker build -q -t process-store-roadrunner "$smoke/roadrunner" >/dev/null
            run roadrunner 18081 serialized process-store-roadrunner ;;
        frankenphp)
            run frankenphp 18082 serialized dunglas/frankenphp:1-php8.3 \
                frankenphp run --config /smoke/frankenphp/Caddyfile ;;
        swoole)
            run swoole 18083 interleaved phpswoole/swoole:php8.3 php /smoke/swoole/server.php ;;
        *) echo "unknown runtime: $runtime" >&2; exit 2 ;;
    esac
done

exit "$failed"
