#!/usr/bin/env bash
set -euo pipefail
cd "$(dirname "$0")/.."
if [ ! -f frontend/package.json ] || [ ! -f backend/composer.json ]; then
    echo "Frontend or backend source files are missing. Clone the EventHub repository and run make bootstrap from its root." >&2
    exit 1
fi
if [ ! -f .env ]; then cp .env.example .env; fi
if [ ! -f frontend/.env ]; then cp frontend/.env.example frontend/.env; fi
if [ ! -f backend/.env ]; then cp backend/.env.example backend/.env; fi
compose=(docker compose -f docker-compose.yml -f docker-compose.app.yml)
"${compose[@]}" config --quiet
"${compose[@]}" build api bitrix
"${compose[@]}" stop frontend api bitrix-delivery event-import-worker event-reconcile email-worker
"${compose[@]}" run --rm --no-deps frontend npm ci
"${compose[@]}" run --rm --no-deps api composer install --no-interaction
"${compose[@]}" up -d --wait --wait-timeout 120
if ! "${compose[@]}" exec -T bitrix test -f /var/www/html/bitrix/modules/main/install/wizard/wizard.php; then
    # Download on the host: some local Docker networks cannot reach the distributor.
    mkdir -p .cache
    archive=.cache/bitrix-standard.tar.gz
    if [ ! -f "$archive" ]; then
        curl --fail --location --retry 3 --connect-timeout 10 --max-time 600 \
            https://www.1c-bitrix.ru/download/standard_encode.tar.gz -o "$archive.part"
        mv "$archive.part" "$archive"
    fi
    "${compose[@]}" cp "$archive" bitrix:/tmp/eventhub-bitrix-standard.tar.gz
fi
"${compose[@]}" exec -T bitrix sh /opt/eventhub/prepare.sh
"${compose[@]}" exec -T bitrix php /opt/eventhub/install.php
"${compose[@]}" exec -T bitrix php /opt/eventhub/migrate.php
"${compose[@]}" exec -T bitrix php /opt/eventhub/seed.php
"${compose[@]}" exec -T api php bin/console cache:clear
"${compose[@]}" exec -T api php bin/console doctrine:migrations:migrate --no-interaction
"${compose[@]}" exec -T api php bin/console app:events:sync
"${compose[@]}" restart bitrix-delivery event-import-worker event-reconcile
source scripts/published-event-id.sh
event_id=$(published_event_id "${compose[@]}")
# Read published ports from Compose so .env and shell overrides are both respected.
frontend_binding=$("${compose[@]}" port frontend 3000)
api_binding=$("${compose[@]}" port api 8000)
bitrix_binding=$("${compose[@]}" port bitrix 80)
proxy_binding=$("${compose[@]}" port proxy 80)
mailpit_binding=$("${compose[@]}" port mailpit 8025)
frontend_port=${frontend_binding##*:}
api_port=${api_binding##*:}
bitrix_port=${bitrix_binding##*:}
proxy_port=${proxy_binding##*:}
mailpit_port=${mailpit_binding##*:}

printf '\nBootstrap завершён. Адреса сервисов:\n'
printf '  Сайт:          http://localhost:%s/events/%s\n' "$frontend_port" "$event_id"
printf '  API:           http://localhost:%s/api/v1/ru/events/%s\n' "$api_port" "$event_id"
printf '  Админка:       http://localhost:%s/bitrix/admin/\n' "$bitrix_port"
printf '  Mailpit:       http://localhost:%s\n' "$mailpit_port"
printf '\nЧерез прокси:\n'
printf '  Сайт:          http://eventhub.127.0.0.1.nip.io:%s/events/%s\n' "$proxy_port" "$event_id"
printf '  API:           http://api.eventhub.127.0.0.1.nip.io:%s/api/v1/ru/events/%s\n' "$proxy_port" "$event_id"
printf '  Админка:       http://bitrix.eventhub.127.0.0.1.nip.io:%s/bitrix/admin/\n' "$proxy_port"
printf '\nПроверка: make app-smoke и make smoke. Инструкция: docs/local-development.md\n'
