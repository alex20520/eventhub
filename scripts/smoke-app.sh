#!/usr/bin/env bash
set -euo pipefail
cd "$(dirname "$0")/.."
set -a
if [ -f .env ]; then source .env; fi
set +a
api="http://localhost:${API_PORT:-8000}"
front="http://localhost:${FRONTEND_PORT:-3000}"
bitrix="http://localhost:${BITRIX_PORT:-8088}"
proxy="http://localhost:${APP_PORT:-8080}"
curl --fail --silent --show-error --max-time 10 "$api/ready" >/dev/null
source scripts/published-event-id.sh
compose=(docker compose -f docker-compose.yml -f docker-compose.app.yml)
event_id=$(published_event_id "${compose[@]}")
echo "Checking published event: $event_id"
curl --fail --silent --show-error --max-time 10 "$api/api/v1/ru/events/$event_id" >/dev/null
curl --fail --silent --show-error --max-time 30 "$front/ru/events/$event_id" | grep -F 'data-event-metadata=' >/dev/null
code=$(curl --silent --output /dev/null --write-out '%{http_code}' --max-time 10 "$bitrix/local/api/events.php")
test "$code" = 401
# Exercise the public routing path too: direct ports do not detect stale upstream IPs.
curl --fail --silent --show-error --retry 10 --retry-delay 1 --retry-connrefused --max-time 10 \
    -H 'Host: api.eventhub.127.0.0.1.nip.io' "$proxy/ready" >/dev/null
curl --fail --silent --show-error --retry 10 --retry-delay 1 --retry-connrefused --max-time 30 \
    -H 'Host: eventhub.127.0.0.1.nip.io' "$proxy/ru/events/$event_id" | grep -F 'data-event-metadata=' >/dev/null
code=$(curl --silent --show-error --retry 10 --retry-delay 1 --retry-connrefused \
    --output /dev/null --write-out '%{http_code}' --max-time 10 \
    -H 'Host: bitrix.eventhub.127.0.0.1.nip.io' "$proxy/local/api/events.php")
test "$code" = 401
echo 'API, database, event page, Bitrix API authentication and public proxy routes: OK'
