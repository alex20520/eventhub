#!/usr/bin/env bash
# Быстрая проверка двойников после запуска. Нужны только bash и curl.
set -euo pipefail

cd "$(dirname "$0")/.."
set -a; [ -f .env ] && . ./.env; set +a

GATEWAY="http://localhost:${GATEWAY_PORT:-8081}"
PARTNER="http://localhost:${PARTNER_PORT:-8082}"
MAILPIT="http://localhost:${MAILPIT_UI_PORT:-8025}"
TOXIPROXY="http://localhost:${TOXIPROXY_API_PORT:-8474}"
AUTH="${GATEWAY_SHOP_ID:-eventhub-shop}:${GATEWAY_SECRET:-test_secret_change_me}"

ok()   { echo "  ✓ $*"; }
fail() { echo "  ✗ $*"; exit 1; }
json_field() { grep -o "\"$1\": *\"[^\"]*\"" | head -1 | sed -E "s/.*\"$1\": *\"([^\"]*)\"/\1/"; }

# На время проверки сбои не мешают: повторяем запрос до 5 раз.
retry() { local i; for i in 1 2 3 4 5; do if out=$("$@" 2>/dev/null); then echo "$out"; return 0; fi; sleep 1; done; return 1; }

echo "Шлюз $GATEWAY"
curl -fsS "$GATEWAY/health" >/dev/null && ok "отвечает" || fail "не отвечает"
KEY="smoke-$(date +%s)-$RANDOM"
PAYMENT=$(retry curl -fsS -m 10 -u "$AUTH" -H "Idempotency-Key: $KEY" -H 'Content-Type: application/json' \
  -d '{"amount":{"value":"100.00","currency":"RUB"},"description":"smoke","metadata":{"order_id":"smoke"}}' \
  "$GATEWAY/v1/payments") || fail "платёж не создаётся"
PAYMENT_ID=$(echo "$PAYMENT" | json_field id)
ok "платёж создан: $PAYMENT_ID"
curl -fsS -u "$AUTH" -X POST "$GATEWAY/v1/test/payments/$PAYMENT_ID/succeed" | grep -q '"succeeded"' && ok "оплачен через тестовую ручку" || fail "не удалось оплатить"
echo "  страница оплаты: ${GATEWAY_PUBLIC_URL:-$GATEWAY}/pay/<id платежа>"

echo "Партнёр $PARTNER"
curl -fsS "$PARTNER/health" >/dev/null && ok "отвечает" || fail "не отвечает"
ORDER="smoke-$(date +%s)-$RANDOM"
echo "  (партнёр бывает медленным: проверка может занять до пары минут)"
# Партнёр иногда выпускает билет, но не отвечает. Тогда повтор по тому же заказу получит
# 409 already_issued — для smoke это успех: билет есть. Без этого скрипт падал на ровном месте.
TICKET="" TICKET_CODE=""
issue_ticket() {
  local i out
  for i in 1 2 3 4 5 6; do
    out=$(curl -sS -m 35 -w '\n%{http_code}' -H "X-Api-Key: ${PARTNER_API_KEY:-partner_test_key}" -H 'Content-Type: application/json' \
      -d "{\"order_id\":\"$ORDER\",\"event_id\":\"smoke\",\"attendee\":{\"name\":\"Smoke\",\"email\":\"smoke@example.com\"}}" \
      "$PARTNER/api/v1/tickets" 2>/dev/null) || { sleep 1; continue; }   # таймаут или обрыв соединения
    TICKET_CODE=${out##*$'\n'}
    TICKET=${out%$'\n'*}
    case "$TICKET_CODE" in 201|409) return 0 ;; esac                   # 5xx — пробуем ещё раз
    sleep 1
  done
  return 1
}
issue_ticket || fail "билет не выпускается за 6 попыток (при включённых сбоях такое бывает редко — запустите ещё раз)"
if [ "$TICKET_CODE" = 201 ]; then
  ok "билет выпущен: $(echo "$TICKET" | json_field ticket_id)"
else
  ok "билет выпущен: $(echo "$TICKET" | json_field ticket_id) (предыдущая попытка выполнилась без ответа, повтор получил 409 already_issued)"
fi

echo "Почта"
curl -fsS "$MAILPIT/api/v1/info" >/dev/null && ok "Mailpit: $MAILPIT" || fail "Mailpit не отвечает"
curl -fsS "$TOXIPROXY/proxies/smtp" | grep -q '"enabled":true' && ok "SMTP на localhost:${SMTP_PORT:-1025} доступен" || echo "  ! SMTP сейчас выключен сбоем — это нормально, подождите несколько минут"

echo "Готово."
