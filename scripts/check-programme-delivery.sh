#!/usr/bin/env bash
set -euo pipefail

cd "$(dirname "$0")/.."

project="eventhub-programme-check-$$-$RANDOM"
export EVENTHUB_TEST_PROJECT="$project"
export EVENTHUB_TEST_NETWORK="$project"
export EVENTHUB_INGRESS_SECRET="${EVENTHUB_INGRESS_SECRET:-$(openssl rand -hex 32)}"
compose=(docker compose -p "$project" -f docker-compose.test.yml --profile delivery)
limit="${DELIVERY_CHECK_TIMEOUT_SECONDS:-60}"
if [[ ! "$limit" =~ ^[1-9][0-9]*$ ]] || ((limit > 60)); then
    printf 'DELIVERY_CHECK_TIMEOUT_SECONDS must be between 1 and 60\n' >&2
    exit 1
fi
token="$(openssl rand -hex 12)"
report_dir="$(pwd)/var/acceptance"
report="$report_dir/$project.log"
mkdir -p "$report_dir"

cleanup() {
    local status=$?
    trap - EXIT
    if ((status != 0)); then
        "${compose[@]}" logs --tail 80 frontend bitrix-delivery event-import-worker || true
    fi
    "${compose[@]}" down --volumes --remove-orphans >/dev/null 2>&1 || true
    exit "$status"
}
trap cleanup EXIT
trap 'exit 130' INT
trap 'exit 143' TERM

exec > >(tee "$report") 2>&1
printf 'Programme delivery acceptance: %s\n' "$project"

"${compose[@]}" up -d --wait postgres bitrix-db bitrix api
if ! "${compose[@]}" exec -T bitrix test -f /var/www/html/bitrix/modules/main/install/wizard/wizard.php; then
    archive=".cache/bitrix-standard.tar.gz"
    if [[ ! -f "$archive" ]]; then
        mkdir -p .cache
        curl --fail --location --retry 3 --connect-timeout 10 --max-time 600 \
            https://www.1c-bitrix.ru/download/standard_encode.tar.gz -o "$archive.part"
        mv "$archive.part" "$archive"
    fi
    "${compose[@]}" cp "$archive" bitrix:/tmp/eventhub-bitrix-standard.tar.gz
    "${compose[@]}" exec -T bitrix sh /opt/eventhub/prepare.sh
fi
user_count="$("${compose[@]}" exec -T bitrix-db mysql -ubitrix -pbitrix_local bitrix -N -e 'SELECT COUNT(*) FROM b_user' 2>/dev/null || true)"
if [[ "${user_count:-0}" == "0" ]]; then
    "${compose[@]}" exec -T bitrix php /opt/eventhub/install.php >/dev/null
fi
"${compose[@]}" exec -T api php bin/console doctrine:migrations:migrate --no-interaction >/dev/null
"${compose[@]}" exec -T bitrix php /opt/eventhub/migrate.php up >/dev/null
"${compose[@]}" exec -T bitrix php /opt/eventhub/seed.php >/dev/null
for check in programme-ui-check.php content-localization-ui-check.php event-end-time-check.php; do
    "${compose[@]}" exec -T bitrix php "/opt/eventhub/acceptance/$check"
done
"${compose[@]}" exec -T api php bin/console app:events:sync >/dev/null
"${compose[@]}" up -d --wait

python3 scripts/check_programme_delivery.py "$project" "$token" "$limit"
printf 'Prototype comparison: computed styles, geometry and screenshots at 320/390/768/1440/1920, RU/EN, light/dark\n'
npm --prefix frontend run test:e2e:catalog -- --grep 'программа мероприятия|классификация мероприятий|тексты мероприятия|время мероприятия|обложка мероприятия|шкала мест|локализация связанных объектов'
printf 'PASS: all CMS → delivery → PostgreSQL → HTTP → SSR checks completed within %ss\n' "$limit"
printf 'Report: %s\n' "$report"
