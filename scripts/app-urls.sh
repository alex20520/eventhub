#!/usr/bin/env bash
set -euo pipefail
cd "$(dirname "$0")/.."

compose=(docker compose -f docker-compose.yml -f docker-compose.app.yml)
proxy=$("${compose[@]}" port proxy 80)
bitrix=$("${compose[@]}" port bitrix 80)
mailpit=$("${compose[@]}" port mailpit 8025)
site="http://eventhub.127.0.0.1.nip.io:${proxy##*:}"
api="http://api.eventhub.127.0.0.1.nip.io:${proxy##*:}"

printf '\nАдреса сервисов:\n'
printf '  Сайт:           %s/ru\n' "$site"
printf '  API:            %s/ready\n' "$api"
if [[ -n ${1:-} ]]; then
    printf '  Мероприятие:    %s/ru/events/%s\n' "$site" "$1"
    printf '  API события:    %s/api/v1/ru/events/%s\n' "$api" "$1"
fi
printf '  Админка:        http://bitrix.eventhub.127.0.0.1.nip.io:%s/bitrix/admin/\n' "${proxy##*:}"
printf '  Админка локально: http://localhost:%s/bitrix/admin/\n' "${bitrix##*:}"
printf '  Mailpit:        http://localhost:%s\n' "${mailpit##*:}"
printf '\nПроверка: make app-smoke и make smoke. Список команд: make help.\n'
