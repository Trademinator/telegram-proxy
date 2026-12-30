#!/usr/bin/env bash
set -euo pipefail
cd "$(dirname "$0")/.."
PHP_BIN="${PHP_BIN:-php}"
for tool in "$PHP_BIN" mariadb-install-db mariadbd mariadb redis-server redis-cli; do
    command -v "$tool" >/dev/null || { echo "Missing tool: $tool" >&2; exit 1; }
done
if [[ "$(id -u)" == 0 ]]; then
    echo "Run disposable integration services as an unprivileged user." >&2
    exit 1
fi

T0_TMP="$(mktemp -d /tmp/tp-t0.XXXXXXXX)"
T0_DB_PID=""
T0_REDIS_PID=""
cleanup() {
    local result=$?
    trap - EXIT
    for pid in "$T0_DB_PID" "$T0_REDIS_PID"; do
        if [[ -n "$pid" ]]; then
            kill "$pid" 2>/dev/null || true
            wait "$pid" 2>/dev/null || true
        fi
    done
    if [[ "$result" == 0 ]]; then
        rm -rf -- "$T0_TMP"
    else
        echo "Disposable service diagnostics retained at $T0_TMP" >&2
    fi
    exit "$result"
}
trap cleanup EXIT
trap 'exit 130' INT
trap 'exit 143' TERM

mariadb-install-db --no-defaults --datadir="$T0_TMP/db" --auth-root-authentication-method=normal >"$T0_TMP/install.log" 2>&1
mariadbd --no-defaults --datadir="$T0_TMP/db" --socket="$T0_TMP/db.sock" \
    --pid-file="$T0_TMP/db.pid" --skip-networking --log-error="$T0_TMP/db.log" &
T0_DB_PID=$!
redis-server --port 0 --unixsocket "$T0_TMP/redis.sock" --unixsocketperm 700 \
    --save "" --appendonly no --dir "$T0_TMP" --logfile "$T0_TMP/redis.log" &
T0_REDIS_PID=$!
ready=false
for ((attempt=0; attempt<100; attempt++)); do
    if mariadb --no-defaults --socket="$T0_TMP/db.sock" -u root -e 'SELECT 1' >/dev/null 2>&1 \
        && redis-cli -s "$T0_TMP/redis.sock" ping >/dev/null 2>&1; then
        ready=true
        break
    fi
    sleep 0.1
done
[[ "$ready" == true ]] || { echo "Disposable services did not start." >&2; exit 1; }
mariadb --no-defaults --socket="$T0_TMP/db.sock" -u root -e 'CREATE DATABASE telegram_proxy_t0'
# Explicit variables isolate this run from any developer .env and cached config.
export APP_ENV=testing APP_DEBUG=false APP_KEY=base64:AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA=
export APP_CONFIG_CACHE="$T0_TMP/config.php"
export DB_CONNECTION=mariadb DB_DATABASE=telegram_proxy_t0 DB_USERNAME=root DB_PASSWORD="" DB_URL=""
export DB_SOCKET="$T0_TMP/db.sock" DB_HOST=localhost
export REDIS_CLIENT=phpredis REDIS_HOST="$T0_TMP/redis.sock" REDIS_PORT=0 REDIS_PASSWORD=null REDIS_USERNAME=null REDIS_URL=""
export REDIS_DB=0 REDIS_CACHE_DB=1 REDIS_PREFIX=t0: REDIS_MAX_RETRIES=0
export CACHE_STORE=array SESSION_DRIVER=array TELEGRAM_BOT_TOKEN="" TELEGRAM_WEBHOOK_SECRET=""
"$PHP_BIN" artisan migrate --force --no-interaction
"$PHP_BIN" artisan migrate:rollback --force --no-interaction
"$PHP_BIN" artisan migrate --force --no-interaction
"$PHP_BIN" artisan config:cache
"$PHP_BIN" artisan proxy:check --connections
"$PHP_BIN" artisan route:list --except-vendor
# Ensure this fresh schema cannot persist command queues or message bodies.
tables="$(mariadb --no-defaults --socket="$T0_TMP/db.sock" -u root -N telegram_proxy_t0 -e 'SHOW TABLES')"
if printf '%s\n' "$tables" | grep -Eq '^(jobs|failed_jobs|job_batches|messages|sessions|cache)$'; then
    echo "Unexpected persistent payload/queue table." >&2
    exit 1
fi
[[ "$(redis-cli -s "$T0_TMP/redis.sock" dbsize)" == 0 ]] || { echo "Startup probe left Redis keys." >&2; exit 1; }
# Negative readiness check must fail, without exposing service diagnostics.
kill "$T0_REDIS_PID"
wait "$T0_REDIS_PID" || true
T0_REDIS_PID=""
if "$PHP_BIN" artisan proxy:check --connections >"$T0_TMP/failure.out" 2>&1; then
    echo "Readiness incorrectly succeeded after Redis stopped." >&2
    exit 1
fi
grep -qx 'redis: failed' "$T0_TMP/failure.out"
echo "Disposable MariaDB/Redis integration: PASS"
