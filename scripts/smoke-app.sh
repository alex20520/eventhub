#!/usr/bin/env bash
set -euo pipefail
cd "$(dirname "$0")/.."
set -a
if [ -f .env ]; then source .env; fi
set +a
bitrix="http://localhost:${BITRIX_PORT:-8088}"
proxy="http://localhost:${APP_PORT:-8080}"
source scripts/published-event-id.sh
compose=(docker compose -f docker-compose.yml -f docker-compose.app.yml)
event_id=$(published_event_id "${compose[@]}")
echo "Checking published event: $event_id"
code=$(curl --silent --output /dev/null --write-out '%{http_code}' --max-time 10 "$bitrix/local/api/events.php")
test "$code" = 401
# Все проверки сайта/API проходят через единственный публичный вход.
curl --fail --silent --show-error --retry 10 --retry-delay 1 --retry-connrefused --max-time 10 \
    -H 'Host: api.eventhub.127.0.0.1.nip.io' "$proxy/ready" >/dev/null
curl --fail --silent --show-error --max-time 10 \
    -H 'Host: api.eventhub.127.0.0.1.nip.io' "$proxy/api/v1/ru/events/$event_id" >/dev/null
curl --fail --silent --show-error --retry 10 --retry-delay 1 --retry-connrefused --max-time 30 \
    -H 'Host: eventhub.127.0.0.1.nip.io' "$proxy/ru/events/$event_id" | grep -F 'data-event-metadata=' >/dev/null
code=$(curl --silent --show-error --retry 10 --retry-delay 1 --retry-connrefused \
    --output /dev/null --write-out '%{http_code}' --max-time 10 \
    -H 'Host: bitrix.eventhub.127.0.0.1.nip.io' "$proxy/local/api/events.php")
test "$code" = 401
echo 'API, database, event page, Bitrix API authentication and public proxy routes: OK'
