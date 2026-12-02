#!/usr/bin/env bash
set -euo pipefail
umask 077
cd "$(dirname "$0")/.."

# Имена и сеть принадлежат только этому запуску; основной Compose не вызывается.
project="eventhub-participant-payment-52-$(date +%Y%m%d%H%M%S)-$$"
export EVENTHUB_TEST_NETWORK="$project"
dc=(docker compose -p "$project" -f docker-compose.test.yml -f docker-compose.participant-payment.yml)
cleanup() {
    local result=$?
    trap - EXIT
    "${dc[@]}" --profile '*' down --volumes --remove-orphans || result=1
    exit "$result"
}
trap cleanup EXIT
trap 'exit 130' INT
trap 'exit 143' TERM
echo "ISOLATED_PROJECT=$project BASE=$(git rev-parse --short HEAD)"
"${dc[@]}" build gateway
"${dc[@]}" run --rm --no-deps api composer install --no-interaction --no-progress
"${dc[@]}" up -d --wait postgres mailpit api gateway
"${dc[@]}" exec -T api php bin/console doctrine:migrations:migrate --no-interaction
"${dc[@]}" exec -T api php -l tests/Fixtures/participant-payment-acceptance.php
"${dc[@]}" exec -T api php tests/Fixtures/participant-payment-acceptance.php
