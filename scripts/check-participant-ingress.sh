#!/usr/bin/env bash
set -euo pipefail
umask 077
cd "$(dirname "$0")/.."

if [[ $# -eq 0 || ( $# -eq 1 && $1 == --check ) ]]; then
    exec python3 scripts/check-registration-compose.py
fi
if [[ $# -ne 1 || $1 != --isolated-docker ]]; then
    echo 'Usage: check-participant-ingress.sh [--check | --isolated-docker]' >&2
    exit 2
fi

export INGRESS_TEST_PROJECT="eventhub-ingress-$(date +%s)-$$"
export EVENTHUB_INGRESS_SECRET
EVENTHUB_INGRESS_SECRET=$(openssl rand -hex 32)
export LOCAL_UID="$(id -u)" LOCAL_GID="$(id -g)"
compose=(docker compose -p "$INGRESS_TEST_PROJECT" -f "$PWD/docker-compose.ingress-test.yml")

cleanup() {
    local status=$?
    trap - EXIT
    "${compose[@]}" down -v --remove-orphans
    exit "$status"
}
trap cleanup EXIT
trap 'exit 130' INT
trap 'exit 143' TERM

python3 scripts/check-registration-compose.py
"${compose[@]}" up -d --wait --wait-timeout 180
export INGRESS_TEST_URL="http://$("${compose[@]}" port proxy 80)"
cd frontend
npm run test:e2e -- --config playwright.ingress.config.ts
