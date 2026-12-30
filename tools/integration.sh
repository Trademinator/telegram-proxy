#!/usr/bin/env bash
set -euo pipefail
cd "$(dirname "$0")/.."
PHP_BIN="${PHP_BIN:-php}"
for tool in "$PHP_BIN" mariadb-install-db mariadbd mariadb redis-server redis-cli openssl python3; do
    command -v "$tool" >/dev/null || { echo "Missing tool: $tool" >&2; exit 1; }
done
if [[ "$(id -u)" == 0 ]]; then
    echo "Run disposable integration services as an unprivileged user." >&2
    exit 1
fi

TP_TMP="$(mktemp -d /tmp/tp-integration.XXXXXXXX)"
TP_DB_PID=""
TP_REDIS_PID=""
cleanup() {
    local result=$?
    trap - EXIT
    for pid in "$TP_DB_PID" "$TP_REDIS_PID"; do
        if [[ -n "$pid" ]]; then
            kill "$pid" 2>/dev/null || true
            wait "$pid" 2>/dev/null || true
        fi
    done
    rm -f -- "$TP_TMP"/{bridge.key,server.key}
    if [[ "$result" == 0 ]]; then
        rm -rf -- "$TP_TMP"
    else
        echo "Disposable service diagnostics retained at $TP_TMP" >&2
    fi
    exit "$result"
}
trap cleanup EXIT
trap 'exit 130' INT
trap 'exit 143' TERM

mariadb-install-db --no-defaults --datadir="$TP_TMP/db" --auth-root-authentication-method=normal >"$TP_TMP/install.log" 2>&1
mariadbd --no-defaults --datadir="$TP_TMP/db" --socket="$TP_TMP/db.sock" \
    --pid-file="$TP_TMP/db.pid" --skip-networking --log-error="$TP_TMP/db.log" &
TP_DB_PID=$!
redis-server --port 0 --unixsocket "$TP_TMP/redis.sock" --unixsocketperm 700 \
    --save "" --appendonly no --dir "$TP_TMP" --logfile "$TP_TMP/redis.log" &
TP_REDIS_PID=$!
ready=false
for ((attempt=0; attempt<100; attempt++)); do
    if mariadb --no-defaults --socket="$TP_TMP/db.sock" -u root -e 'SELECT 1' >/dev/null 2>&1 \
        && redis-cli -s "$TP_TMP/redis.sock" ping >/dev/null 2>&1; then
        ready=true
        break
    fi
    sleep 0.1
done
[[ "$ready" == true ]] || { echo "Disposable services did not start." >&2; exit 1; }
mariadb --no-defaults --socket="$TP_TMP/db.sock" -u root -e 'CREATE DATABASE telegram_proxy_integration'
# Explicit variables isolate this run from any developer .env and cached config.
export PROXY_DISPOSABLE_INTEGRATION=1
export BCRYPT_ROUNDS=4
export APP_ENV=testing APP_DEBUG=false APP_KEY=base64:AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA=
export APP_CONFIG_CACHE="$TP_TMP/config.php"
export DB_CONNECTION=mariadb DB_DATABASE=telegram_proxy_integration DB_USERNAME=root DB_PASSWORD="" DB_URL=""
export DB_SOCKET="$TP_TMP/db.sock" DB_HOST=localhost
export REDIS_CLIENT=phpredis REDIS_HOST="$TP_TMP/redis.sock" REDIS_PORT=0 REDIS_PASSWORD=null REDIS_USERNAME=null REDIS_URL=""
export REDIS_DB=0 REDIS_CACHE_DB=1 REDIS_PREFIX=tp-integration: PROXY_REDIS_STATE_DB=2 PROXY_REDIS_STATE_URL="" REDIS_MAX_RETRIES=0
export CACHE_STORE=array SESSION_DRIVER=array TELEGRAM_BOT_TOKEN="" TELEGRAM_WEBHOOK_SECRET=""
"$PHP_BIN" artisan migrate --force --no-interaction
"$PHP_BIN" artisan migrate:rollback --force --no-interaction
"$PHP_BIN" artisan migrate --force --no-interaction
"$PHP_BIN" artisan config:cache
"$PHP_BIN" artisan proxy:check --connections
"$PHP_BIN" artisan route:list --except-vendor
"$PHP_BIN" vendor/bin/phpunit -c phpunit.integration.xml
"$PHP_BIN" artisan proxy:settings heartbeat_seconds | grep -qx 'heartbeat_seconds=45'
"$PHP_BIN" artisan proxy:prune
export PHP_BIN
openssl req -x509 -newkey rsa:2048 -nodes -days 1 -subj /CN=localhost -addext subjectAltName=DNS:localhost -keyout "$TP_TMP/server.key" -out "$TP_TMP/server.pem" 2>/dev/null
python3 tools/socket_test.py "$TP_TMP"
[[ "$(redis-cli -s "$TP_TMP/redis.sock" -n 2 --scan --pattern "*proxy:leases:*" | wc -l)" == 0 ]]
# Ensure this fresh schema cannot persist command queues or message bodies.
tables="$(mariadb --no-defaults --socket="$TP_TMP/db.sock" -u root -N telegram_proxy_integration -e 'SHOW TABLES')"
if printf '%s\n' "$tables" | grep -Eq '^(jobs|failed_jobs|job_batches|messages|sessions|cache)$'; then
    echo "Unexpected persistent payload/queue table." >&2
    exit 1
fi
[[ "$(redis-cli -s "$TP_TMP/redis.sock" dbsize)" == 0 ]] || { echo "Startup probe left Redis keys." >&2; exit 1; }
# Negative readiness check must fail, without exposing service diagnostics.
kill "$TP_REDIS_PID"
wait "$TP_REDIS_PID" || true
TP_REDIS_PID=""
if "$PHP_BIN" artisan proxy:check --connections >"$TP_TMP/failure.out" 2>&1; then
    echo "Readiness incorrectly succeeded after Redis stopped." >&2
    exit 1
fi
grep -qx 'redis: failed' "$TP_TMP/failure.out"
echo "Disposable MariaDB/Redis integration: PASS"
