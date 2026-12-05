#!/usr/bin/env bash
set -euo pipefail
cd "$(dirname "$0")/.."
compose=(docker compose -f docker-compose.yml -f docker-compose.app.yml)
seed=$("${compose[@]}" exec -T bitrix php /opt/eventhub/seed.php --demo)
event_id=$(sed -n 's/^DEMO_EVENT_ID=\([0-9][0-9]*\)$/\1/p' <<< "$seed")
[[ $event_id =~ ^[0-9]+$ ]] || { echo 'Битрикс не вернул ID демо-конференции.' >&2; exit 1; }
"${compose[@]}" exec -T api php bin/console app:events:sync
"${compose[@]}" exec -T postgres psql -X -U eventhub -d eventhub --single-transaction \
    -v ON_ERROR_STOP=1 -v event_id="$event_id" <<'SQL'
SELECT organizer_source_id FROM organizer_assignment WHERE event_id = :'event_id' \gset
INSERT INTO identity_user (id, normalized_email, roles, organizer_source_id)
VALUES (gen_random_uuid(), 'organizer@example.test', '["ROLE_ORGANIZER"]', :'organizer_source_id'),
       (gen_random_uuid(), 'admin@example.test', '["ROLE_ADMIN"]', NULL),
       (gen_random_uuid(), 'participant@example.test', '[]', NULL)
ON CONFLICT (normalized_email) DO UPDATE SET roles = EXCLUDED.roles, organizer_source_id = EXCLUDED.organizer_source_id;

INSERT INTO identity_user (id, normalized_email, roles)
SELECT gen_random_uuid(), 'demo-load-' || n || '@example.test', '[]'
FROM generate_series(1, 5000) AS n
ON CONFLICT (normalized_email) DO NOTHING;
SQL
printf 'Готово. Мероприятие /ru/events/%s. Вход по коду из Mailpit.\n' "$event_id"
