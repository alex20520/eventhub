#!/usr/bin/env bash
set -euo pipefail
umask 077
cd "$(dirname "$0")/.."
if [[ $# -gt 1 || ($# -eq 1 && $1 != --gateway-only) ]]; then
    echo "Usage: $0 [--gateway-only]" >&2
    exit 2
fi

project="eventhub-partial-payment-25-$(date +%Y%m%d%H%M%S)-$$"
export EVENTHUB_TEST_NETWORK="$project"
dc=(docker compose -p "$project" -f docker-compose.test.yml -f docker-compose.participant-payment.yml)
mkdir -p backend/var/acceptance
log="backend/var/acceptance/$project.log"
exec > >(tee "$log") 2>&1
cleanup() {
    local result=$?
    trap - EXIT
    "${dc[@]}" --profile '*' down --volumes --remove-orphans || result=1
    echo "ACCEPTANCE_LOG=$log RESULT=$result"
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
if [[ ${1:-} != --gateway-only ]]; then
    "${dc[@]}" exec -T api php bin/phpunit --testdox \
        tests/Payment/PaymentOfferReplacementTest.php \
        tests/Payment/CompetingPaymentsTest.php \
        tests/Payment/PaymentCancellationIntegrationTest.php
fi
"${dc[@]}" exec -T -e PARTIAL_GROUP_PAYMENT_ACCEPTANCE=1 api \
    php bin/phpunit --testdox tests/Payment/PartialGroupPaymentAcceptanceTest.php
