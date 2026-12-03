#!/usr/bin/env bash
# Genuine browser -> Next BFF -> generated SDK -> Symfony -> PostgreSQL ->
# email worker -> Mailpit acceptance for the free registration flow.
set -euo pipefail
umask 077

cd "$(dirname "$0")/.."

if [[ $# -eq 1 && $1 == --check ]]; then
    exec python3 scripts/check-registration-compose.py
fi
if [[ $# -ne 1 || $1 != --isolated-docker ]]; then
    echo 'Usage: run-registration-acceptance.sh [--check | --isolated-docker]' >&2
    exit 2
fi
if [[ -n ${EVENTHUB_REGISTRATION_PROJECT:-} || -n ${EVENTHUB_REGISTRATION_NETWORK:-} ]]; then
    echo 'Project/network overrides are disabled: the runner must own its isolated resources.' >&2
    exit 2
fi

front_port=${REGISTRATION_FRONT_PORT:-3300}
mailpit_port=${REGISTRATION_MAILPIT_PORT:-38025}
run_id=${REAL_REGISTRATION_RUN_ID:-$(date +%Y%m%d%H%M%S)}
if [[ ! "$run_id" =~ ^[a-zA-Z0-9_-]+$ ]]; then
    echo 'Invalid acceptance run identifier.' >&2
    exit 2
fi
project="eventhub-real-registration-$(date +%s)-$$-$RANDOM"
network=$project
state_dir="$(pwd)/var/acceptance"
state_file="$state_dir/registration-real-$run_id-state.json"
storage_dir="$(mktemp -d "${TMPDIR:-/tmp}/eventhub-registration-$run_id.XXXXXX")"
storage_state="$storage_dir/storage.json"
auth_report="$state_dir/registration-real-$run_id-auth.json"
create_report="$state_dir/registration-real-$run_id-create.json"
mail_report="$state_dir/registration-real-$run_id-mail.json"
report_file="$state_dir/registration-real-$run_id.json"
log_file="$state_dir/registration-real-$run_id.log"
mkdir -p "$state_dir"
chmod 700 "$storage_dir"
: > "$storage_state"
chmod 600 "$storage_state"
: > "$log_file"
exec > >(tee -a "$log_file") 2>&1

export EVENTHUB_TEST_NETWORK="$network"
export LOCAL_UID="${LOCAL_UID:-$(id -u)}"
export LOCAL_GID="${LOCAL_GID:-$(id -g)}"
export REGISTRATION_FRONT_PORT="$front_port"
export EVENTHUB_INGRESS_SECRET="$(openssl rand -hex 32)"
export REGISTRATION_MAILPIT_PORT="$mailpit_port"
export REAL_REGISTRATION_RUN_ID="$run_id"
export REAL_REGISTRATION_BASE_URL="http://127.0.0.1:$front_port"
export REAL_REGISTRATION_MAILPIT_URL="http://127.0.0.1:$mailpit_port"
export REAL_REGISTRATION_ACCEPTANCE_STATE="$state_file"
export REAL_REGISTRATION_STORAGE_STATE="$storage_state"
export REAL_REGISTRATION_USE_STORAGE_STATE=true
export REAL_REGISTRATION_REPRESENTATIVE_EMAIL="eventhub-real-representative-$run_id@example.test"
export REAL_REGISTRATION_PARTICIPANT_EMAIL="eventhub-real-participant-$run_id@example.test"

compose=(docker compose -p "$project" -f docker-compose.test.yml -f docker-compose.registration.yml)

wait_for_http() {
    local name=$1
    local url=$2
    shift 2
    local deadline=$((SECONDS + 120))

    until curl --fail --silent --show-error --max-time 2 -o /dev/null "$@" "$url"; do
        if ((SECONDS >= deadline)); then
            echo "Timed out waiting for $name readiness." >&2
            return 1
        fi
        sleep 2
    done
    echo "$name is ready"
}

cleanup() {
    local status=$?
    trap - EXIT
    if [[ -s "$storage_state" ]]; then
        "${compose[@]}" exec -T frontend \
            node src/tests/registration-real/revoke-session.mjs < "$storage_state" || status=1
    fi
    # Remove only the private directory created by this invocation.
    rm -rf -- "$storage_dir" || status=1
    echo 'Transient authenticated state removed.'
    "${compose[@]}" --profile '*' down --remove-orphans || status=$?
    printf '\nAcceptance evidence present:\n'
    for evidence in "$auth_report" "$create_report" "$mail_report" "$report_file"; do
        if [[ -f "$evidence" ]]; then
            printf '  %s\n' "$evidence"
        fi
    done
    printf 'Acceptance log: %s\n' "$log_file"
    printf 'Isolated volumes are retained under Compose project %s.\n' "$project"
    exit "$status"
}
trap cleanup EXIT
trap 'exit 130' INT
trap 'exit 143' TERM

echo "Starting isolated project $project (run $run_id)"
"${compose[@]}" run --rm --no-deps api composer install --no-interaction >/dev/null
"${compose[@]}" --profile registration --profile delivery up -d --wait --wait-timeout 120 \
    postgres bitrix-db bitrix api mailpit frontend-cache-init frontend proxy
wait_for_http 'Symfony API via ingress' "http://127.0.0.1:$front_port/ready" \
    -H 'Host: api.eventhub.127.0.0.1.nip.io'
wait_for_http 'Mailpit' "http://127.0.0.1:$mailpit_port/api/v1/info"
wait_for_http 'frontend' "http://127.0.0.1:$front_port/api/health"

if ! "${compose[@]}" exec -T bitrix test -f /var/www/html/bitrix/modules/main/install/wizard/wizard.php; then
    if [[ -f .cache/bitrix-standard.tar.gz ]]; then
        "${compose[@]}" cp .cache/bitrix-standard.tar.gz bitrix:/tmp/eventhub-bitrix-standard.tar.gz
    fi
    "${compose[@]}" exec -T bitrix sh /opt/eventhub/prepare.sh
fi

bitrix_users=$("${compose[@]}" exec -T bitrix-db mysql -ubitrix -pbitrix_local bitrix -N -e 'SELECT COUNT(*) FROM b_user' 2>/dev/null || echo 0)
if [[ "${bitrix_users:-0}" -eq 0 ]]; then
    "${compose[@]}" exec -T bitrix php /opt/eventhub/install.php >/dev/null
fi
"${compose[@]}" exec -T bitrix php /opt/eventhub/migrate.php up >/dev/null
"${compose[@]}" exec -T bitrix php /opt/eventhub/seed.php >/dev/null
"${compose[@]}" exec -T api php bin/console cache:clear >/dev/null
"${compose[@]}" exec -T api php bin/console doctrine:migrations:migrate --no-interaction >/dev/null
"${compose[@]}" exec -T api php bin/console app:events:sync >/dev/null
event_id=$("${compose[@]}" exec -T postgres psql -X -U eventhub -d eventhub -Atq \
    -v ON_ERROR_STOP=1 \
    -c "SELECT source_id FROM event_content WHERE published = true AND price_amount_minor IS NULL ORDER BY source_id LIMIT 1;")
if [[ ! "$event_id" =~ ^[0-9]+$ ]]; then
    echo 'No published free event found in the isolated Symfony projection.' >&2
    exit 1
fi
export REAL_REGISTRATION_EVENT_ID="$event_id"
"${compose[@]}" up -d --wait --wait-timeout 120 email-worker

echo 'Phase 1: real guest login from Mailpit'
(
    cd frontend
    REAL_REGISTRATION_REPORT="$auth_report" \
    REAL_REGISTRATION_USE_STORAGE_STATE=false npx playwright test --config=playwright.registration-real.config.ts \
        registration-real.auth.spec.ts
)
chmod 600 "$storage_state"

echo 'Phase 2: pause the worker and create/replay the free registration'
"${compose[@]}" stop email-worker >/dev/null
(
    cd frontend
    REAL_REGISTRATION_REPORT="$create_report" \
    npx playwright test --config=playwright.registration-real.config.ts \
        registration-real.create.spec.ts
)

group_id=$(node -e "const fs=require('fs'); process.stdout.write(JSON.parse(fs.readFileSync(process.argv[1],'utf8')).groupId)" "$state_file")
event_id=$(node -e "const fs=require('fs'); process.stdout.write(JSON.parse(fs.readFileSync(process.argv[1],'utf8')).eventId)" "$state_file")
"${compose[@]}" exec -T api php tests/Fixtures/registration-real-check.php "$group_id" "$event_id" pending

echo 'Phase 3: resume delivery and verify selected Mailpit messages'
"${compose[@]}" start email-worker >/dev/null
(
    cd frontend
    REAL_REGISTRATION_REPORT="$mail_report" \
    npx playwright test --config=playwright.registration-real.config.ts \
        registration-real.mail.spec.ts
)

"${compose[@]}" exec -T api php tests/Fixtures/registration-real-check.php "$group_id" "$event_id" sent

node - "$auth_report" "$create_report" "$mail_report" "$report_file" "$run_id" "$event_id" "$group_id" <<'NODE'
const fs = require('node:fs')

const [authPath, createPath, mailPath, aggregatePath, runId, eventId, groupId] =
    process.argv.slice(2)

function readReport(path) {
    const report = JSON.parse(fs.readFileSync(path, 'utf8'))
    if (report.status !== 'passed' || report.tests?.length !== 1 ||
        report.tests[0].status !== 'passed') {
        throw new Error('A real acceptance phase did not pass exactly one test')
    }
    return report
}

const aggregate = {
    runId,
    eventId,
    groupId,
    phases: {
        auth: readReport(authPath),
        create: readReport(createPath),
        mail: readReport(mailPath),
    },
}

fs.writeFileSync(aggregatePath, `${JSON.stringify(aggregate, null, 2)}\n`, { mode: 0o600 })
NODE

echo "REAL_ACCEPTANCE_OK group=$group_id event=$event_id"
