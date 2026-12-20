#!/bin/bash
set -euo pipefail

cd "$(dirname "$0")/../.."
if [[ "${PERMIT_RECORDING_PROFILE:-}" == egg-dealer-renewal ]]; then
    root="${PERMIT_RECORDING_DIR:-$(mktemp -d "${TMPDIR:-/tmp}/lgu-egg-renewal.XXXXXXXX")}"
    for case_name in band formula; do
        PERMIT_RECORDING_PROFILE="egg-dealer-renewal-$case_name" PERMIT_RECORDING_DIR="$root/$case_name" \
            bash tests/e2e-pw/record-permit-scenario.sh
    done
    exit 0
fi
if [[ "${PERMIT_RECORDING_PROFILE:-}" == renewal-issued-qr && -z "${PERMIT_RECORDING_RENEWAL_OUTCOME:-}" ]]; then
    root="${PERMIT_RECORDING_DIR:-$(mktemp -d "${TMPDIR:-/tmp}/lgu-issued-qr.XXXXXXXX")}"
    for outcome in confirmed final_unpaid pending; do
        PERMIT_RECORDING_RENEWAL_OUTCOME="$outcome" PERMIT_RECORDING_DIR="$root/$outcome" \
            bash tests/e2e-pw/record-permit-scenario.sh
    done
    exit 0
fi
if [[ "${PERMIT_RECORDING_PROFILE:-}" =~ ^(building|excavation|demolition)-issued-qr$ && -z "${PERMIT_RECORDING_BUILDING_OUTCOME:-}" ]]; then
    root="${PERMIT_RECORDING_DIR:-$(mktemp -d "${TMPDIR:-/tmp}/lgu-${PERMIT_RECORDING_PROFILE}.XXXXXXXX")}"
    for outcome in confirmed final_unpaid pending; do
        PERMIT_RECORDING_BUILDING_OUTCOME="$outcome" PERMIT_RECORDING_DIR="$root/$outcome" \
            bash tests/e2e-pw/record-permit-scenario.sh
    done
    exit 0
fi
if [[ "${PERMIT_RECORDING_PROFILE:-}" == renewal-treasury-decrease && -z "${PERMIT_RECORDING_TREASURY_DECISION:-}" ]]; then
    root="${PERMIT_RECORDING_DIR:-$(mktemp -d "${TMPDIR:-/tmp}/lgu-treasury-decrease.XXXXXXXX")}"
    for decision in credit refund; do
        PERMIT_RECORDING_TREASURY_DECISION="$decision" PERMIT_RECORDING_DIR="$root/$decision" \
            bash tests/e2e-pw/record-permit-scenario.sh
    done
    exit 0
fi
if [[ "${PERMIT_RECORDING_PROFILE:-}" =~ ^(building|excavation|demolition)-treasury$ && -z "${PERMIT_RECORDING_BUILDING_TREASURY:-}" ]]; then
    root="${PERMIT_RECORDING_DIR:-$(mktemp -d "${TMPDIR:-/tmp}/lgu-${PERMIT_RECORDING_PROFILE}.XXXXXXXX")}"
    for outcome in increase credit refund; do
        PERMIT_RECORDING_BUILDING_TREASURY="$outcome" PERMIT_RECORDING_DIR="$root/$outcome" \
            bash tests/e2e-pw/record-permit-scenario.sh
    done
    exit 0
fi
if [[ "${PERMIT_WALKTHROUGH_MODE:-}" != "" && ( "${PERMIT_RECORDING_PROFILE:-}" != blank-store || "${PERMIT_RECORDING_DB_DRIVER:-}" != sqlite || "${PERMIT_RECORDING_FRESH_BOOTSTRAP:-0}" != 1 || ! "${PERMIT_WALKTHROUGH_MODE}" =~ ^(manual|verify)$ ) ]]; then
    echo 'Walkthrough mode requires the fresh SQLite blank-store profile.' >&2
    exit 1
fi
database="lgu_recording_$(php -r 'echo bin2hex(random_bytes(6));')"
recording_driver="${PERMIT_RECORDING_DB_DRIVER:-mysql}"
if [[ "$recording_driver" != mysql ]] && [[ ! "$recording_driver" =~ ^(sqlite|pgsql)$ || "${PERMIT_RECORDING_PROFILE:-}" != blank-store || "${PERMIT_RECORDING_FRESH_BOOTSTRAP:-0}" != 1 || "${PERMIT_RECORDING_BOOTSTRAP_RECOVERY:-0}" != 0 ]]; then
    echo 'SQLite and PostgreSQL require the fresh blank-store bootstrap profile.' >&2
    exit 1
fi
export PERMIT_RECORDING_DB_DRIVER="$recording_driver"
server_pid=''
worker_pid=''
queue_connection=sync
case "${PERMIT_RECORDING_PROFILE:-}" in
    building-browser|riverglen-building|excavation-permit|demolition-permit|demolition-corrections|demolition-approved-corrections|demolition-issued-qr|demolition-treasury|excavation-corrections|excavation-approved-corrections|excavation-issued-qr|excavation-treasury|building-corrections|building-approved-corrections|building-issued-qr|building-treasury)
        export LGU_RECORDING_DB="$database"
        export PERMIT_RECORDING_DIR="${PERMIT_RECORDING_DIR:-$(mktemp -d "${TMPDIR:-/tmp}/lgu-building-permit.XXXXXXXX")}"
        mkdir -p "$PERMIT_RECORDING_DIR"
        ;;
    blank-store|riverglen|operator-handoff|measured-fees|paired-measured-fees)
        queue_connection=database
        export LGU_RECORDING_DB="$database"
        export PERMIT_RECORDING_DIR="${PERMIT_RECORDING_DIR:-$(mktemp -d "${TMPDIR:-/tmp}/lgu-blank-store.XXXXXXXX")}"
        mkdir -p "$PERMIT_RECORDING_DIR"
        ;;
    fresh-fish-renewal|egg-dealer-renewal-band|egg-dealer-renewal-formula|paired-renewal|riverglen-renewal|riverglen-prior-renewal|riverglen-broader-renewal|renewal-fee-editor|renewal-correction|renewal-supplemental-receipt|renewal-issued-qr|renewal-treasury-decrease)
        export LGU_RECORDING_DB="$database"
        export PERMIT_RECORDING_DIR="${PERMIT_RECORDING_DIR:-$(mktemp -d "${TMPDIR:-/tmp}/lgu-renewal.XXXXXXXX")}"
        mkdir -p "$PERMIT_RECORDING_DIR"
        ;;
esac
recording_port="${PERMIT_RECORDING_PORT:-8765}"
if [[ ! "$recording_port" =~ ^[0-9]{1,5}$ ]] || (( 10#$recording_port < 1024 || 10#$recording_port > 65535 )); then
    echo 'Choose a valid non-privileged recording port.' >&2
    exit 1
fi
export PERMIT_RECORDING_URL="http://${PERMIT_RECORDING_HOST:-127.0.0.1}:$recording_port"
created=0
recording_database() {
    if [[ "$recording_driver" == pgsql ]]; then
        APP_ENV=local DB_CONNECTION=pgsql DB_URL='' DB_DATABASE="${PERMIT_RECORDING_PG_MAINTENANCE_DATABASE:-postgres}" \
            php tests/e2e-pw/permit-recording-db.php "$@"
    else
        php tests/e2e-pw/permit-recording-db.php "$@"
    fi
}
cleanup() {
    if [[ -n "$worker_pid" ]]; then
        kill "$worker_pid" 2>/dev/null || true
        wait "$worker_pid" 2>/dev/null || true
    fi
    if [[ -n "$server_pid" ]]; then
        kill "$server_pid" 2>/dev/null || true
        wait "$server_pid" 2>/dev/null || true
    fi
    if [[ -n "${manifest:-}" ]]; then rm -f "$manifest"; fi
    if [[ "$created" = 1 ]]; then
        recording_database drop "$database"
    fi
    if [[ -n "${sqlite_directory:-}" ]]; then
        rm -f "$database" "$database-journal" "$database-wal" "$database-shm" "$database.bootstrap.lock"
        rmdir "$sqlite_directory"
    fi
}
trap cleanup EXIT
trap 'exit 130' INT
trap 'exit 143' TERM

fresh_bootstrap="${PERMIT_RECORDING_FRESH_BOOTSTRAP:-0}"
bootstrap_recovery="${PERMIT_RECORDING_BOOTSTRAP_RECOVERY:-0}"
if [[ "$bootstrap_recovery" == 1 && "$fresh_bootstrap" != 1 ]]; then
    echo 'The bootstrap recovery rehearsal requires a fresh bootstrap.' >&2
    exit 1
fi
if [[ "$fresh_bootstrap" == 1 ]]; then
    if [[ "${PERMIT_RECORDING_PROFILE:-}" != blank-store ]]; then
        echo 'Use the blank-store profile for a fresh bootstrap.' >&2
        exit 1
    fi
    if [[ "$recording_driver" == sqlite ]]; then
        sqlite_directory="$(mktemp -d /tmp/lgu-sqlite-recording.XXXXXXXX)"
        database="$sqlite_directory/$database.sqlite"
        export LGU_RECORDING_DB="$database"
    else
        recording_database empty "$database"
        created=1
    fi
else
    recording_database create "$database"
    created=1
fi

if [[ "$fresh_bootstrap" == 1 ]]; then
    export APP_KEY="$(php -r 'echo "base64:".base64_encode(random_bytes(32));')"
    manifest="$(mktemp "${TMPDIR:-/tmp}/lgu-bootstrap.XXXXXXXX")"
    instance_key=principal-walkthrough
    if [[ "$bootstrap_recovery" == 1 ]]; then instance_key=acme-local; fi
    printf 'key: %s\nurl: %s\ndatabase: %s\n' "$instance_key" "$PERMIT_RECORDING_URL" "$database" > "$manifest"
    bootstrap_recovery_step() {
        APP_ENV=testing APP_URL="$PERMIT_RECORDING_URL" APP_CURRENCY=PHP DB_CONNECTION=mysql DB_URL='' DB_DATABASE="$database" \
            CACHE_STORE=array MAIL_MAILER=array php tests/e2e-pw/permit-bootstrap-recovery.php "$1" "$manifest"
    }
    run_bootstrap() {
        APP_ENV=testing APP_URL="$PERMIT_RECORDING_URL" APP_CURRENCY=PHP DB_CONNECTION="$recording_driver" DB_URL='' DB_DATABASE="$database" \
            CACHE_STORE=array MAIL_MAILER=array composer lgu:bootstrap -- --manifest="$manifest" --no-interaction
    }
    if [[ "$bootstrap_recovery" == 1 ]]; then
        interrupted=0
        LGU_BOOTSTRAP_ADMIN_EMAIL=preparer@recording.test LGU_BOOTSTRAP_ADMIN_PASSWORD='RecordingOnly2026!' \
            bootstrap_recovery_step interrupt || interrupted=$?
        if [[ "$interrupted" != 75 ]]; then
            echo "Expected ACME bootstrap interruption after the database claim, got $interrupted." >&2
            exit 1
        fi
        bootstrap_recovery_step verify-interrupted
    fi
    LGU_BOOTSTRAP_ADMIN_EMAIL=preparer@recording.test LGU_BOOTSTRAP_ADMIN_PASSWORD='RecordingOnly2026!' run_bootstrap
    run_bootstrap
    APP_ENV=testing APP_URL="$PERMIT_RECORDING_URL" DB_CONNECTION="$recording_driver" DB_URL='' DB_DATABASE="$database" \
        php tests/e2e-pw/permit-bootstrap-recording-staff.php
fi
if [[ "${PERMIT_RECORDING_PROFILE:-}" == building-permit ]]; then
    (
        export APP_ENV=testing DB_CONNECTION=mysql DB_URL='' DB_DATABASE="$database" CACHE_STORE=array MAIL_MAILER=array
        php artisan migrate --path=database/migrations/2026_12_18_190000_add_building_permit_intake.php --path=database/migrations/2026_12_18_200000_create_building_document_corrections.php --path=database/migrations/2026_12_18_210000_link_building_document_rereviews.php --force
        php artisan permits:scenario --building
    )
    exit 0
fi
building_rehearsal() {
    APP_ENV=testing APP_URL="$PERMIT_RECORDING_URL" DB_CONNECTION=mysql DB_URL='' DB_DATABASE="$database" CACHE_STORE=array MAIL_MAILER=array "$@"
}
if [[ "${PERMIT_RECORDING_PROFILE:-}" == building-browser || "${PERMIT_RECORDING_PROFILE:-}" == riverglen-building || "${PERMIT_RECORDING_PROFILE:-}" == excavation-permit || "${PERMIT_RECORDING_PROFILE:-}" == demolition-permit || "${PERMIT_RECORDING_PROFILE:-}" == demolition-corrections || "${PERMIT_RECORDING_PROFILE:-}" == demolition-approved-corrections || "${PERMIT_RECORDING_PROFILE:-}" == demolition-issued-qr || "${PERMIT_RECORDING_PROFILE:-}" == demolition-treasury || "${PERMIT_RECORDING_PROFILE:-}" == excavation-corrections || "${PERMIT_RECORDING_PROFILE:-}" == excavation-approved-corrections || "${PERMIT_RECORDING_PROFILE:-}" == excavation-issued-qr || "${PERMIT_RECORDING_PROFILE:-}" == excavation-treasury || "${PERMIT_RECORDING_PROFILE:-}" == building-corrections || "${PERMIT_RECORDING_PROFILE:-}" == building-approved-corrections || "${PERMIT_RECORDING_PROFILE:-}" == building-issued-qr || "${PERMIT_RECORDING_PROFILE:-}" == building-treasury ]]; then
    building_rehearsal php artisan migrate --path=database/migrations/2026_12_18_190000_add_building_permit_intake.php --path=database/migrations/2026_12_18_200000_create_building_document_corrections.php --path=database/migrations/2026_12_18_210000_link_building_document_rereviews.php --path=database/migrations/2026_12_18_220000_add_excavation_permit_commissioning.php --path=database/migrations/2026_12_18_230000_create_permit_service_settings.php --force
    building_rehearsal php tests/e2e-pw/building-rehearsal.php setup
fi
renewal_rehearsal() {
    APP_ENV=testing APP_URL="$PERMIT_RECORDING_URL" DB_CONNECTION=mysql DB_URL='' DB_DATABASE="$database" CACHE_STORE=array MAIL_MAILER=array \
        php tests/e2e-pw/renewal-rehearsal.php "$@"
}
case "${PERMIT_RECORDING_PROFILE:-}" in
    fresh-fish-renewal|egg-dealer-renewal-band|egg-dealer-renewal-formula|paired-renewal|riverglen-renewal|riverglen-prior-renewal|riverglen-broader-renewal|renewal-fee-editor|renewal-correction|renewal-supplemental-receipt|renewal-issued-qr|renewal-treasury-decrease)
        renewal_revision="$(renewal_rehearsal setup)"
        if [[ ! "$renewal_revision" =~ ^[1-9][0-9]*$ ]]; then
            echo 'Could not prepare the disposable renewal fixture.' >&2
            exit 1
        fi
        export PERMIT_DEVELOPMENT_RENEWAL_REVISION_ID="$renewal_revision"
        ;;
esac
XCHANGE_QR_ENABLED=false APP_ENV=testing APP_DEBUG=false APP_URL="$PERMIT_RECORDING_URL" DB_CONNECTION="$recording_driver" DB_URL='' DB_DATABASE="$database" SESSION_DRIVER=database CACHE_STORE=array RESPONSE_CACHE_DRIVER=array MAIL_MAILER=log QUEUE_CONNECTION="$queue_connection" \
    php -d display_errors=0 -S "127.0.0.1:$recording_port" -t "${PERMIT_WALKTHROUGH_RUNTIME_ROOT:+$PERMIT_WALKTHROUGH_RUNTIME_ROOT/}public" tests/e2e-pw/permit-recording-router.php > "${PERMIT_RECORDING_DIR:-${TMPDIR:-/tmp}}/lgu-permit-recording-server.log" 2>&1 &
server_pid=$!
ready=0
for attempt in {1..50}; do
    if [[ "$(curl -fsS "http://127.0.0.1:$recording_port/__recording_identity" 2>/dev/null || true)" = "$database" ]]; then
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
    building-browser|riverglen-building|excavation-permit|demolition-permit|demolition-corrections|demolition-approved-corrections|demolition-issued-qr|demolition-treasury|excavation-corrections|excavation-approved-corrections|excavation-issued-qr|excavation-treasury|building-corrections|building-approved-corrections|building-issued-qr|building-treasury)
        node tests/e2e-pw/building-permit.cjs
        building_rehearsal php tests/e2e-pw/building-rehearsal.php verify
        echo "Building Permit captures saved in $PERMIT_RECORDING_DIR"
        ;;
    blank-store|riverglen|operator-handoff|measured-fees|paired-measured-fees)
        APP_ENV=testing APP_URL="$PERMIT_RECORDING_URL" DB_CONNECTION="$recording_driver" DB_URL='' DB_DATABASE="$database" QUEUE_CONNECTION=database CACHE_STORE=array MAIL_MAILER=array \
            php artisan queue:work database --sleep=1 --tries=1 --timeout=30 > "$PERMIT_RECORDING_DIR/Import worker.log" 2>&1 &
        worker_pid=$!
        if [[ -n "${PERMIT_WALKTHROUGH_MODE:-}" ]]; then
            bundle="$PERMIT_RECORDING_DIR/commissioning-upload-bundle.zip"
            php tests/e2e-pw/prepare-permit-upload-bundle.php "$bundle"
            echo "Upload bundle: $bundle"
        fi
        if [[ "${PERMIT_WALKTHROUGH_MODE:-}" == manual ]]; then
            echo "Guided Commissioning: $PERMIT_RECORDING_URL/admin/permit-workflow/guide"
            echo 'Synthetic staff: preparer@recording.test, verifier@recording.test, approver@recording.test'
            echo 'Password for each synthetic staff account: RecordingOnly2026!'
            echo 'Ctrl-C stops the walkthrough and removes its disposable database.'
        fi
        node tests/e2e-pw/blank-store-commissioning.cjs
        if [[ "$bootstrap_recovery" == 1 ]]; then
            bootstrap_recovery_step upgrade
            verify_url="$(zbarimg --quiet --raw "$PERMIT_RECORDING_DIR/Permit QR check.png")"
            if [[ "$verify_url" != "$PERMIT_RECORDING_URL"/permits/verify/* ]]; then
                echo 'Expected the ACME permit verification URL on the disposable server.' >&2
                exit 1
            fi
            curl -fsS "$verify_url" > "$PERMIT_RECORDING_DIR/ACME public verification after upgrade.html"
            rg 'TEST-STAFF-PERMIT' "$PERMIT_RECORDING_DIR/ACME public verification after upgrade.html" >/dev/null
            echo "Verified the original permit QR still opens public verification after the upgrade."
        fi
        ;;
    fresh-fish-renewal|egg-dealer-renewal-band|egg-dealer-renewal-formula|paired-renewal|riverglen-renewal|riverglen-prior-renewal|riverglen-broader-renewal|renewal-fee-editor|renewal-correction|renewal-supplemental-receipt|renewal-issued-qr|renewal-treasury-decrease)
        node tests/e2e-pw/renewal-checkout.cjs
        renewal_rehearsal verify
        echo "Renewal captures saved in $PERMIT_RECORDING_DIR"
        ;;
    commerce) APP_ENV=testing APP_URL="$PERMIT_RECORDING_URL" DB_CONNECTION=mysql DB_URL='' DB_DATABASE="$database" CACHE_STORE=array MAIL_MAILER=array node tests/e2e-pw/permit-commerce.cjs ;;
    pricing) node tests/e2e-pw/pricing-calculator.cjs ;;
    instant|commissioned|development) node tests/e2e-pw/instant-checkout.cjs ;;
    *) node tests/e2e-pw/permit-recording.cjs ;;
esac
