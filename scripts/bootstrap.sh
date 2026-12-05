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
if ! grep -Eq '^EVENTHUB_INGRESS_SECRET=[a-f0-9]{64}$' .env; then
    ingress_secret=$(openssl rand -hex 32)
    sed -i '/^EVENTHUB_INGRESS_SECRET=/d' .env
    printf '\nEVENTHUB_INGRESS_SECRET=%s\n' "$ingress_secret" >> .env
    unset ingress_secret
fi
compose=(docker compose -f docker-compose.yml -f docker-compose.app.yml)
"${compose[@]}" config --quiet
"${compose[@]}" build api bitrix
"${compose[@]}" stop frontend api bitrix-delivery event-import-worker event-reconcile email-worker payment-worker payment-refund payment-reconcile
"${compose[@]}" run --rm --no-deps frontend npm ci
"${compose[@]}" run --rm --no-deps api composer install --no-interaction
"${compose[@]}" up -d --wait --wait-timeout 120 api bitrix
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
"${compose[@]}" up -d --wait --wait-timeout 720
source scripts/published-event-id.sh
event_id=$(published_event_id "${compose[@]}")
printf '\nBootstrap завершён.\n'
bash scripts/app-urls.sh "$event_id"
