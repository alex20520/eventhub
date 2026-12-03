#!/usr/bin/env bash
set -euo pipefail
cd "$(dirname "$0")/.."

project="eventhub-delivery-check-$$-$RANDOM"
export EVENTHUB_TEST_PROJECT=$project
export EVENTHUB_TEST_NETWORK=$project
export EVENTHUB_INGRESS_SECRET="${EVENTHUB_INGRESS_SECRET:-$(openssl rand -hex 32)}"
compose=(docker compose -p "$project" -f docker-compose.test.yml --profile delivery)
limit=${DELIVERY_CHECK_TIMEOUT_SECONDS:-60}

release_import_lock() {
    if [[ -v lock_process ]]; then
        pg "SELECT pg_terminate_backend(pid) FROM pg_stat_activity WHERE application_name = '$lock_name'" >/dev/null
        wait "$lock_process" 2>/dev/null || true
        unset lock_process
    fi
}

cleanup() {
    local status=$? cleanup_status
    trap - EXIT
    if "${compose[@]}" --profile reconcile down --volumes --remove-orphans; then
        :
    else
        cleanup_status=$?
        printf 'FAIL: cleanup of %s (exit %s)\n' "$project" "$cleanup_status" >&2
        if (( status == 0 )); then
            status=$cleanup_status
        fi
    fi
    if [[ -v lock_process ]]; then
        kill "$lock_process" 2>/dev/null || true
        wait "$lock_process" 2>/dev/null || true
    fi
    exit "$status"
}
trap cleanup EXIT
trap 'exit 130' INT
trap 'exit 143' TERM

probe() {
    "${compose[@]}" exec -T bitrix php /opt/eventhub/acceptance/delivery-probe.php "$@"
}

api() {
    "${compose[@]}" exec -T bitrix curl --silent --max-time 4 "$@" "http://api:8000/api/v1/ru/events/$source_id"
}

pg() {
    "${compose[@]}" exec -T postgres psql -U eventhub -d eventhub -Atq -c "$1"
}

wait_for() {
    local label=$1 start=$SECONDS
    shift
    while (( SECONDS - start < limit )); do
        if "$@"; then
            printf 'PASS: %s (%ss)\n' "$label" "$((SECONDS - start))"
            return 0
        fi
        sleep 1
    done
    printf 'FAIL: %s within %ss\n' "$label" "$limit" >&2
    return 1
}

pages_have_marker() {
    local id html
    for id in "${page_ids[@]}"; do
        html=$("${compose[@]}" exec -T bitrix curl --silent --fail --max-time 8 \
            -H 'Accept-Language: ru' "http://proxy/ru/events/$id") || return 1
        grep -Fq -- "$marker" <<< "$html" || return 1
    done
}

capacity_projected() {
    local response
    response=$(api --fail) &&
        jq -e --argjson capacity "$capacity_target" '.event.capacity == $capacity' <<< "$response" >/dev/null &&
        [[ $(pg "SELECT COUNT(*) FROM event_content WHERE source_id = '$source_id' AND source_version >= $capacity_version") == 1 ]]
}

job_pending() {
    [[ $(pg "SELECT COUNT(*) FROM bitrix_import_job WHERE event_id = 'bitrix-$last_id' AND completed_at IS NULL") == 1 ]]
}

import_lock_held() {
    [[ $(pg "SELECT COUNT(*) FROM pg_locks l JOIN pg_stat_activity a ON a.pid = l.pid WHERE a.application_name = '$lock_name' AND l.locktype = 'advisory' AND l.granted") == 1 ]]
}

job_claimed() {
    [[ $(pg "SELECT COUNT(*) FROM bitrix_import_job WHERE event_id = 'bitrix-$last_id' AND completed_at IS NULL AND attempts = 1 AND lease_expires_at > CURRENT_TIMESTAMP") == 1 ]]
}

job_recovered() {
    [[ $(pg "SELECT COUNT(*) FROM bitrix_import_job WHERE event_id = 'bitrix-$last_id' AND completed_at IS NOT NULL AND attempts = 2 AND lease_expires_at IS NULL") == 1 ]]
}

event_is_hidden() {
    [[ $(api --output /dev/null --write-out '%{http_code}') == 404 ]]
}

printf 'Isolated delivery stand: %s\n' "$project"
# Prepare empty databases before starting the consumers.
"${compose[@]}" up -d --wait postgres bitrix-db bitrix api
# Этот сценарий владеет стендом и убирает его своим EXIT trap.
EVENTHUB_TEST_EXTERNAL_CLEANUP=1 bash scripts/run-change-tests.sh
"${compose[@]}" up -d --wait

before=$("${compose[@]}" exec -T bitrix php /opt/eventhub/acceptance/ui-admin-check.php show)
[[ "$before" =~ capacity=([0-9]+) ]]
capacity_before=${BASH_REMATCH[1]}
[[ "$before" =~ version=([0-9]+) ]]
version_before=${BASH_REMATCH[1]}
capacity_target=57
if (( capacity_before == capacity_target )); then
    capacity_target=58
fi
result=$("${compose[@]}" exec -T bitrix php /opt/eventhub/acceptance/ui-admin-check.php save-capacity "$capacity_target")
echo "$result"
[[ "$result" =~ element=([0-9]+) ]]
source_id=${BASH_REMATCH[1]}
[[ "$result" =~ version=([0-9]+) ]]
capacity_version=${BASH_REMATCH[1]}
(( capacity_version > version_before ))
wait_for 'Symfony projected the editor change' capacity_projected

speaker=$(probe get speaker)
mapfile -t page_ids < <(jq -r '.sourceIds[]' <<< "$speaker")
(( ${#page_ids[@]} >= 2 ))
for id in "${page_ids[@]}"; do
    "${compose[@]}" exec -T bitrix curl --silent --fail --max-time 30 "http://proxy/ru/events/$id" >/dev/null
done

marker="Live biography $(date +%s%N)"
changed_at=$SECONDS
probe set speaker "$(printf '%s' "$marker" | base64 -w0)" >/dev/null
wait_for 'normal delivery updated all related pages without resaving the events' pages_have_marker
elapsed=$((SECONDS - changed_at))
(( elapsed <= 60 ))
printf 'PASS: normal delivery from CMS edit to related pages took %ss (limit 60s)\n' "$elapsed"

"${compose[@]}" stop api event-import-worker
baseline=$(probe last-id)
marker="Delivery biography $(date +%s%N)"
changed_at=$SECONDS
probe set speaker "$(printf '%s' "$marker" | base64 -w0)" >/dev/null
elapsed=$((SECONDS - changed_at))
(( elapsed < 5 ))
printf 'PASS: CMS saved the related content in %ss while Symfony was stopped\n' "$elapsed"
last_id=$(probe last-id)
[[ "$baseline" =~ ^[0-9]+$ && "$last_id" =~ ^[0-9]+$ ]]
(( last_id > baseline ))
wait_for 'Bitrix retained the notification for retry while Symfony was stopped' probe retry "$baseline"
"${compose[@]}" stop bitrix-delivery
"${compose[@]}" up -d --wait api
"${compose[@]}" start bitrix-delivery
wait_for 'Symfony persisted the notification while the import worker was stopped' job_pending
# Hold the same advisory lock as syncOne(): the real worker can durably claim
# this job, but cannot import/acknowledge it before we kill its process.
job_source_id=$(pg "SELECT source_id FROM bitrix_import_job WHERE event_id = 'bitrix-$last_id'")
[[ "$job_source_id" =~ ^[0-9]+$ ]]
lock_name="eventhub-delivery-crash-$$"
lock_log=$(mktemp /tmp/eventhub-delivery-lock.XXXXXX)
"${compose[@]}" exec -T -e "PGAPPNAME=$lock_name" postgres psql -U eventhub -d eventhub -v ON_ERROR_STOP=1 \
    -c "SELECT pg_advisory_lock(hashtextextended('$job_source_id', 20261122)); SELECT pg_sleep(180)" >"$lock_log" 2>&1 &
lock_process=$!
wait_for 'test acquired the import lock' import_lock_held
"${compose[@]}" start event-import-worker
wait_for 'import worker claimed the persisted job before the crash' job_claimed
"${compose[@]}" kill --signal SIGKILL event-import-worker
job_claimed
"${compose[@]}" start event-import-worker
release_import_lock
# Let the real 60-second lease expire; do not manufacture recovery via SQL.
(limit=${DELIVERY_CRASH_TIMEOUT_SECONDS:-90}; wait_for 'restarted worker reclaimed and completed the interrupted job' job_recovered)
wait_for 'related event pages show the new speaker biography after both workers restarted' pages_have_marker

"${compose[@]}" stop bitrix-delivery event-import-worker
venue=$(probe get venue)
mapfile -t page_ids < <(jq -r '.sourceIds[]' <<< "$venue")
(( ${#page_ids[@]} >= 1 ))
marker="Reconciled venue $(date +%s%N)"
changed_at=$SECONDS
probe set venue "$(printf '%s' "$marker" | base64 -w0)" >/dev/null
"${compose[@]}" --profile reconcile up -d --wait event-reconcile
wait_for 'periodic reconciliation recovered the missed venue edit' pages_have_marker
printf 'RECOVERY: missed venue edit to related pages took %ss (test reconciliation interval %ss)\n' \
    "$((SECONDS - changed_at))" "${BITRIX_RECONCILE_INTERVAL:-5}"

changed_at=$SECONDS
"${compose[@]}" exec -T bitrix php /opt/eventhub/acceptance/ui-admin-check.php unpublish
wait_for 'periodic reconciliation hid the unpublished event' event_is_hidden
printf 'RECOVERY: missed unpublish notification to public API 404 took %ss\n' "$((SECONDS - changed_at))"
[[ $(pg "SELECT COUNT(*) FROM event_content WHERE source_id = '$source_id' AND published = false") == 1 ]]
printf 'PASS: the unpublished event projection remains stored\n'

"${compose[@]}" --profile reconcile stop event-reconcile
