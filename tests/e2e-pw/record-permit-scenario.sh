#!/bin/bash
set -euo pipefail

cd "$(dirname "$0")/../.."
database="lgu_recording_$(php -r 'echo bin2hex(random_bytes(6));')"
server_pid=''
worker_pid=''
queue_connection=sync
case "${PERMIT_RECORDING_PROFILE:-}" in
    blank-store|riverglen|operator-handoff|measured-fees)
        queue_connection=database
        export LGU_RECORDING_DB="$database"
        export PERMIT_RECORDING_DIR="${PERMIT_RECORDING_DIR:-$(mktemp -d "${TMPDIR:-/tmp}/lgu-blank-store.XXXXXXXX")}"
        mkdir -p "$PERMIT_RECORDING_DIR"
        ;;
esac
if [[ "${PERMIT_RECORDING_PROFILE:-}" == measured-fees ]]; then
    export PERMIT_DEVELOPMENT_MEASURED_FEE_SKU="$(node -p "require('./tests/Fixtures/blank-store-commissioning/measured-fees/manifest.json').sku")"
fi
export PERMIT_RECORDING_URL="http://${PERMIT_RECORDING_HOST:-127.0.0.1}:8765"
created=0
cleanup() {
    if [[ -n "$worker_pid" ]]; then
        kill "$worker_pid" 2>/dev/null || true
        wait "$worker_pid" 2>/dev/null || true
    fi
    if [[ -n "$server_pid" ]]; then
        kill "$server_pid" 2>/dev/null || true
        wait "$server_pid" 2>/dev/null || true
    fi
    if [[ "$created" = 1 ]]; then
        php tests/e2e-pw/permit-recording-db.php drop "$database"
    fi
}
trap cleanup EXIT
trap 'exit 130' INT
trap 'exit 143' TERM

php tests/e2e-pw/permit-recording-db.php create "$database"
created=1
APP_ENV=testing APP_DEBUG=false APP_URL="$PERMIT_RECORDING_URL" DB_CONNECTION=mysql DB_URL='' DB_DATABASE="$database" SESSION_DRIVER=database CACHE_STORE=array RESPONSE_CACHE_DRIVER=array MAIL_MAILER=log QUEUE_CONNECTION="$queue_connection" \
    php -S 127.0.0.1:8765 -t public tests/e2e-pw/permit-recording-router.php > /private/tmp/lgu-permit-recording-server.log 2>&1 &
server_pid=$!
ready=0
for attempt in {1..50}; do
    if [[ "$(curl -fsS http://127.0.0.1:8765/__recording_identity 2>/dev/null || true)" = "$database" ]]; then
        ready=1
        break
    fi
    kill -0 "$server_pid" 2>/dev/null || break
    sleep 0.2
done
if [[ "$ready" != 1 ]]; then
    echo 'The isolated recording server could not start safely.' >&2
    exit 1
fi
case "${PERMIT_RECORDING_PROFILE:-}" in
    blank-store|riverglen|operator-handoff|measured-fees)
        APP_ENV=testing APP_URL="$PERMIT_RECORDING_URL" DB_CONNECTION=mysql DB_URL='' DB_DATABASE="$database" QUEUE_CONNECTION=database CACHE_STORE=array MAIL_MAILER=array \
            php artisan queue:work database --sleep=1 --tries=1 --timeout=30 > "$PERMIT_RECORDING_DIR/Import worker.log" 2>&1 &
        worker_pid=$!
        node tests/e2e-pw/blank-store-commissioning.cjs
        ;;
    commerce) APP_ENV=testing APP_URL="$PERMIT_RECORDING_URL" DB_CONNECTION=mysql DB_URL='' DB_DATABASE="$database" CACHE_STORE=array MAIL_MAILER=array node tests/e2e-pw/permit-commerce.cjs ;;
    pricing) node tests/e2e-pw/pricing-calculator.cjs ;;
    instant|commissioned|development) node tests/e2e-pw/instant-checkout.cjs ;;
    *) node tests/e2e-pw/permit-recording.cjs ;;
esac
