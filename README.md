# EventHub

Локальный запуск приложений: `make bootstrap`, проверка: `make app-smoke`.
Подробности и адреса: [локальная разработка](docs/local-development.md).
Frontend, backend, Битрикс и инфраструктура входят в [один репозиторий](docs/repositories.md).

Сайт и API публикуются только через Nginx на `APP_PORT`; порты контейнеров 3000 и 8000
на хост не выводятся. Перед первым ручным запуском задайте в корневом `.env`
`EVENTHUB_INGRESS_SECRET` из `openssl rand -hex 32`; `make bootstrap` создаёт его автоматически.
Конфигурация и проверки: [ingress участника](frontend/docs/participant-ingress.md).
Обычные E2E используют HTTP ingress на Node.js без управления Docker. Скрипты
`check-participant-ingress.sh` и `run-registration-acceptance.sh` с флагом `--check`
проверяют конфигурацию Compose; полный стенд запускается с `--isolated-docker`
на выделенном хосте или CI, поскольку этот режим создаёт и удаляет сеть Docker.

Ниже сохранена исходная документация тестовых двойников; команды `make up` и `make smoke` относятся к ним.

## Тестовые двойники внешних сервисов

Настоящий эквайринг и почтовый сервис подключать не нужно. Здесь лежат их тестовые двойники, которые поднимаются одной командой:

- **платёжный шлюз** — API платежей и возвратов, страница оплаты, уведомления (webhook) на ваш сервер;
- **API партнёра** — выпуск и отмена билетов на партнёрские воркшопы (для задания со звёздочкой);
- **почта** — SMTP-сервер Mailpit: письма никуда не уходят, их видно в веб-интерфейсе.

Двойники ведут себя как сервисы из ТЗ: медлят, ошибаются, присылают уведомления с опозданием и повторно. Насколько часто — настраивается переменными окружения (см. «Сбои»). Ваш сервис будут проверять на этих же двойниках с включёнными сбоями.

Как сервисы связаны между собой — на [схеме](eventhub-services.svg), задание — в [ТЗ](ТЗ%20для%20кандидата.md).

## Быстрый старт

Нужны Docker и Docker Compose v2. Свободные порты: 8081, 8082, 1025, 8025, 8474 (меняются в `.env`; `docker compose`, `make` и `smoke.sh` берут их оттуда).

```bash
cp .env.example .env
docker compose up -d --build
./scripts/smoke.sh          # проверка, что всё поднялось
```

То же через make: `make up`, `make smoke`.

| Что | Адрес с хоста | Адрес из docker-сети `eventhub-doubles` |
| --- | --- | --- |
| API шлюза | http://localhost:8081 | http://gateway:8080 |
| Страница оплаты | http://localhost:8081/pay/{id} | — (её открывает пользователь в браузере) |
| API партнёра | http://localhost:8082 | http://partner:8080 |
| SMTP | localhost:1025 | smtp:1025 |
| Письма (Mailpit) | http://localhost:8025 | http://mailpit:8025 |
| Toxiproxy API (сбои почты) | http://localhost:8474 | http://toxiproxy:8474 |

## Как подключить ваш сервис

**Вариант 1. Сервис запущен на хосте** (`symfony serve`, `npm run dev`). Обращайтесь к двойникам через `localhost`. Уведомления шлюз шлёт на адрес из `GATEWAY_WEBHOOK_URL` в `.env`, например `http://host.docker.internal:8000/_internal/payment/notifications`. После правки `.env` выполните `docker compose up -d`.

**Вариант 2. Сервис в своём docker compose.** Подключите его к сети двойников (сначала поднимите двойники — сеть создаётся ими):

```yaml
services:
  api:
    # ...
    networks: [default, eventhub]

networks:
  eventhub:
    external: true
    name: eventhub-doubles
```

Тогда адреса — из правой колонки таблицы, а `GATEWAY_WEBHOOK_URL` указывает на ваш сервис внутри сети, например `http://api:8000/_internal/payment/notifications`.

Почта в Symfony: `MAILER_DSN=smtp://localhost:1025` (вариант 1) или `MAILER_DSN=smtp://smtp:1025` (вариант 2).

## Платёжный шлюз

Все запросы к `/v1/*` — с Basic-авторизацией `GATEWAY_SHOP_ID:GATEWAY_SECRET`. Все `POST` требуют заголовок `Idempotency-Key` (до 64 символов): повтор с тем же ключом и тем же телом возвращает тот же результат, с тем же ключом и другим телом — `409 idempotency_key_reused`. Это верно и для одновременных запросов: если первый запрос с этим ключом ещё обрабатывается, повтор дождётся его и вернёт тот же результат.

Суммы — строкой в рублях: `{"value": "1500.00", "currency": "RUB"}`.

### Создать платёж — `POST /v1/payments`

```bash
curl -u eventhub-shop:test_secret_change_me \
  -H 'Idempotency-Key: 6f1c2a8e-...' -H 'Content-Type: application/json' \
  -d '{
        "amount": {"value": "1500.00", "currency": "RUB"},
        "description": "Конференция, 1 место",
        "metadata": {"order_id": "42"},
        "return_url": "http://localhost:3000/orders/42",
        "notification_url": "http://host.docker.internal:8000/_internal/payment/notifications"
      }' \
  http://localhost:8081/v1/payments
```

| Поле | Обязательно | Что это |
| --- | --- | --- |
| `amount` | да | Сумма |
| `description` | нет | До 128 символов, видна на странице оплаты |
| `metadata` | нет | Ваши данные, до 16 ключей; возвращаются в платеже и в уведомлениях |
| `return_url` | нет | Куда вернуть пользователя после страницы оплаты |
| `notification_url` | нет | Куда слать уведомления по этому платежу; если нет — `GATEWAY_WEBHOOK_URL` |

Ответ:

```json
{
  "id": "2f0b5c1e-7c1a-4a0e-9a8b-3c1d2e4f5a6b",
  "status": "pending",
  "paid": false,
  "amount": {"value": "1500.00", "currency": "RUB"},
  "refunded_amount": {"value": "0.00", "currency": "RUB"},
  "description": "Конференция, 1 место",
  "metadata": {"order_id": "42"},
  "confirmation": {"type": "redirect", "confirmation_url": "http://localhost:8081/pay/2f0b5c1e-..."},
  "created_at": "2026-11-20T10:00:00.000Z",
  "expires_at": "2026-11-20T11:00:00.000Z",
  "test": true
}
```

Пользователя отправляете на `confirmation.confirmation_url`. Там две кнопки: «Оплатить» и «Отказаться». После нажатия шлюз возвращает его на `return_url`.

Статусы: `pending` → `succeeded` (оплачен) или `canceled` (отказ или истёк срок `GATEWAY_PAYMENT_TTL_MINUTES`; причина — в `cancellation_details.reason`).

### Получить платёж — `GET /v1/payments/{id}`

### Вернуть деньги — `POST /v1/refunds`

```json
{"payment_id": "2f0b5c1e-...", "amount": {"value": "1500.00", "currency": "RUB"}, "description": "Отмена записи"}
```

Возврат возможен только по оплаченному платежу, можно частями, в сумме — не больше платежа (в том числе при одновременных запросах на возврат — лишний получит `409 refund_exceeds_payment`). Ответ — объект возврата со статусом `succeeded`. Посмотреть: `GET /v1/refunds/{id}`.

### Уведомления (webhook)

Шлюз шлёт `POST` с JSON на `notification_url` платежа или на `GATEWAY_WEBHOOK_URL`:

```json
{
  "id": "b7e1...",
  "type": "notification",
  "event": "payment.succeeded",
  "created_at": "2026-11-20T10:03:12.000Z",
  "object": { "id": "2f0b5c1e-...", "status": "succeeded", "metadata": {"order_id": "42"} }
}
```

События: `payment.succeeded`, `payment.canceled`, `refund.succeeded`. В `object` — платёж или возврат целиком, в том же виде, что отдаёт API.

Заголовки:

- `X-Gateway-Event-Id` — идентификатор уведомления (совпадает с `id` в теле);
- `X-Gateway-Signature` — `sha256=` + HMAC-SHA256 от сырого тела запроса с ключом `GATEWAY_SECRET`.

```php
$raw = $request->getContent();
$expected = 'sha256=' . hash_hmac('sha256', $raw, $_ENV['GATEWAY_SECRET']);
if (!hash_equals($expected, (string) $request->headers->get('X-Gateway-Signature'))) {
    return new Response('', 401);
}
```

Ответьте `2xx` за 10 секунд — иначе шлюз повторит доставку с растущим интервалом (5, 10, 20 … до 300 секунд), всего до `GATEWAY_WEBHOOK_MAX_ATTEMPTS` попыток. Как и в ТЗ, уведомление может прийти с опозданием до 10 минут и может прийти повторно.

Запланированные доставки хранятся в состоянии шлюза и переживают его перезапуск: после рестарта шлюз дошлёт их (а попытку, прерванную рестартом, повторит — это ещё один повод быть готовым к дублям).

### Ручки для автотестов

Чтобы автотесты не открывали браузер, действие пользователя на странице оплаты можно сымитировать запросом (с той же Basic-авторизацией, без сбоев):

- `POST /v1/test/payments/{id}/succeed` — «пользователь оплатил»;
- `POST /v1/test/payments/{id}/cancel` — «пользователь отказался».

Уведомления после них уходят так же, как после кнопок на странице.

## API партнёра

Все запросы — с заголовком `X-Api-Key: <PARTNER_API_KEY>`.

| Метод | Что делает |
| --- | --- |
| `POST /api/v1/tickets` | Выпустить билет. Тело: `{"order_id": "42", "event_id": "W-7", "attendee": {"name": "Иван", "email": "ivan@example.com"}}`. Ответ `201` — билет со статусом `issued` и номером `ticket_id` |
| `GET /api/v1/tickets?order_id=42` | Все билеты по заказу, включая отменённые: `{"items": [...]}` |
| `GET /api/v1/tickets/{ticket_id}` | Один билет |
| `POST /api/v1/tickets/{ticket_id}/cancel` | Отменить билет; повторная отмена ничего не ломает |

Если по `order_id` уже есть действующий билет, партнёр обычно отвечает `409 already_issued` с номером этого билета, но иногда выпускает ещё один и отвечает `201`.

Как и в ТЗ, партнёр бывает медленным (до 30 секунд), иногда отвечает ошибкой `5xx`, а иногда не отвечает вовсе — соединение висит около двух минут и обрывается. Это касается всех методов.

Запрос без ответа не значит, что ничего не произошло: часть таких запросов партнёр успевает выполнить — билет выпущен или отменён, а ответ так и не пришёл. То же у шлюза: платёж или возврат, на который не пришёл ответ, мог быть создан.

## Почта

SMTP без TLS, логин и пароль не нужны (любые тоже принимаются). Все письма — в Mailpit: http://localhost:8025.

Для автотестов у Mailpit есть [API](https://mailpit.axllent.org/docs/api-v1/): например, `GET /api/v1/messages` — список писем, `DELETE /api/v1/messages` — очистить ящик.

Как и в ТЗ, часть писем отправляется по 20–30 секунд, а иногда SMTP недоступен несколько минут. Изнутри docker-сети (`smtp:1025`) соединение в это время отклоняется (`Connection refused`). С хоста (`localhost:1025`) соединение сначала принимается — порт держит Docker — и сразу обрывается до приветствия сервера; клиенты обычно пишут что-то вроде «Connection unexpectedly closed». Обе ошибки означают одно и то же: почта сейчас недоступна.

## Сбои

Значения по умолчанию лежат в `.env.example`. Поменять: правка `.env` и `docker compose up -d`. Или на лету, без перезапуска:

```bash
curl http://localhost:8081/_admin/chaos                       # текущие значения шлюза
curl -X PUT http://localhost:8082/_admin/chaos \
  -H 'Content-Type: application/json' -d '{"timeout_rate": 0.5}'  # партнёр: половина запросов без ответа
curl -X POST http://localhost:8082/_admin/chaos/reset         # вернуть значения из .env
```

В `PUT /_admin/chaos` ключи — имена переменных без префикса в нижнем регистре: `GATEWAY_WEBHOOK_DUPLICATE_RATE` → `webhook_duplicate_rate`.

| Переменная | По умолчанию | Что делает |
| --- | --- | --- |
| `GATEWAY_LATENCY_MAX_MS` | 300 | Задержка ответа API шлюза, до N мс |
| `GATEWAY_ERROR_RATE` | 0.01 | Доля ответов `500/503` |
| `GATEWAY_TIMEOUT_RATE` | 0.01 | Доля запросов без ответа |
| `GATEWAY_TIMEOUT_COMMIT_RATE` | 0.5 | Из запросов без ответа — доля тех, что всё же выполнились (платёж или возврат создан) |
| `GATEWAY_HANG_SECONDS` | 120 | Сколько висит запрос без ответа |
| `GATEWAY_WEBHOOK_DELAY_MAX_SECONDS` | 3 | Обычная задержка уведомления |
| `GATEWAY_WEBHOOK_LATE_RATE` | 0.1 | Доля опоздавших уведомлений |
| `GATEWAY_WEBHOOK_LATE_MAX_SECONDS` | 600 | Насколько может опоздать уведомление |
| `GATEWAY_WEBHOOK_DUPLICATE_RATE` | 0.1 | Доля уведомлений, которые придут повторно |
| `GATEWAY_WEBHOOK_MAX_ATTEMPTS` | 8 | Попыток доставки, если ваш сервер не ответил `2xx` |
| `PARTNER_FAST_LATENCY_MAX_MS` | 300 | Задержка обычного (не медленного) ответа партнёра, до N мс |
| `PARTNER_SLOW_RATE` | 0.3 | Доля медленных ответов партнёра |
| `PARTNER_SLOW_MAX_SECONDS` | 30 | Максимальная длительность медленного ответа |
| `PARTNER_ERROR_RATE` | 0.05 | Доля ответов `5xx` |
| `PARTNER_TIMEOUT_RATE` | 0.1 | Доля запросов без ответа |
| `PARTNER_TIMEOUT_COMMIT_RATE` | 0.5 | Из запросов без ответа — доля тех, что всё же выполнились (билет выпущен или отменён) |
| `PARTNER_HANG_SECONDS` | 120 | Сколько висит запрос без ответа |
| `PARTNER_DUPLICATE_RATE` | 0.3 | Доля повторных запросов, на которые выпускается ещё один билет |
| `MAIL_SLOW_RATE` | 0.1 | Доля медленных SMTP-соединений |
| `MAIL_SLOW_LATENCY_MS` | 3500 | Задержка на каждый ответ SMTP-сервера (~7 ответов на письмо) |
| `MAIL_SLOW_JITTER_MS` | 1000 | Разброс этой задержки, ± N мс |
| `MAIL_OUTAGE_RATE` | 0.1 | Вероятность отключения SMTP при каждой проверке |
| `MAIL_OUTAGE_CHECK_SECONDS` | 600 | Как часто проверять, не пора ли отключить SMTP |
| `MAIL_OUTAGE_SECONDS` | 180 | На сколько отключается SMTP |

Сбои почты меняются через `.env` или напрямую через [API Toxiproxy](https://github.com/Shopify/toxiproxy#http-api). Например, выключить SMTP на время теста: `curl -X POST http://localhost:8474/proxies/smtp -d '{"enabled":false}'`, включить — то же с `true`.

Медленный SMTP задаёт toxic `slow` в Toxiproxy. Контейнер `mail-chaos` раз в 10 секунд проверяет, что он на месте, и восстанавливает его (например, после перезапуска Toxiproxy). Поэтому удалять `slow` вручную бесполезно: чтобы убрать медленную почту, поставьте `MAIL_SLOW_RATE=0` или выполните `make calm`.

Для спокойной локальной отладки: `make calm` выключает все сбои до следующего перезапуска, `make chaos-default` возвращает их.

## Отладка

- Логи: `docker compose logs -f gateway` (то же для `partner`, `mail-chaos`). Каждая строка — JSON: запросы, попытки доставки уведомлений, сработавшие сбои.
- `GET /_admin/state` у шлюза и партнёра — всё состояние: платежи, возвраты, билеты.
- `GET http://localhost:8081/_admin/deliveries` — попытки доставки уведомлений: куда, с каким ответом.
- `GET /_admin/summary` — сводка по платежам и билетам.
- `make reset` — очистить платежи, билеты и письма. Состояние хранится в docker-томах и переживает перезапуск; `docker compose down -v` удаляет всё.

`/_admin/*` не требует авторизации и есть только у двойников — у настоящих сервисов этих ручек нет.
