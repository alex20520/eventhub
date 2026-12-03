# Вход участника через Nginx

`docker-compose.app.yml` публикует сайт и API через Nginx на `APP_PORT`.
Next.js слушает `frontend:3000`, Symfony — `api:8000` в сети Docker без host ports.
Не добавляйте публикации этих портов при развёртывании. Доступ к Docker и сети
приложения предоставляется только доверенным сервисам и оператору.
Bitrix и тестовые двойники сохраняют свои средства локальной отладки.

Публичные адреса по умолчанию:

- Сайт: `http://eventhub.127.0.0.1.nip.io:8080`.
- API: `http://api.eventhub.127.0.0.1.nip.io:8080`.

При другом `APP_PORT` замените порт. `NEXT_PUBLIC_FRONT_URL` должен содержать
точный публичный origin сайта; Compose устанавливает его для frontend.
Запросы из браузера участника используют только `/api/participant/`.
API hostname остаётся входом через Nginx с перезаписанными forwarding-заголовками.

## Секрет сервера

Создайте `EVENTHUB_INGRESS_SECRET` командой `openssl rand -hex 32` и сохраните
в корневом `.env` или секретном окружении развёртывания. `make bootstrap` создаёт
значение, если корректного ещё нет. Не добавляйте его в `NEXT_PUBLIC_*`, Git,
браузерную конфигурацию или отчёты. Не публикуйте вывод `docker compose config`,
`docker inspect` или `nginx -T`: они содержат конфигурацию с секретом.

Compose передаёт одинаковое значение только Nginx и Next.js. Nginx проверяет
формат при старте и подставляет только эту переменную в шаблон `nginx.conf`;
переменные Nginx вроде `$remote_addr` сохраняются. Для ротации замените секрет
и пересоздайте оба сервиса вместе. До совпадения запросы будут отклоняться.

На входе Nginx заменяет `X-EventHub-Client-IP` адресом TCP-соединения,
а `X-EventHub-Ingress-Secret` — серверным секретом. Клиентские `Forwarded`,
`X-Forwarded-For`, `X-Real-IP`, `X-Forwarded-Host` не задают источник.
В API и Bitrix ingress-заголовки удаляются.
Перед страницами и API Next.js Proxy проверяет секрет
с постоянным временем сравнения и единственный корректный IPv4/IPv6.
Отказ возвращает `403 invalid_ingress`, а отсутствующая/неверная конфигурация —
`503 ingress_unavailable`, с `Cache-Control: no-store`, до вызова обработчика/API.
Проверка действует также на серверные страницы с личными данными и Server Actions.
Healthcheck `/api/health`, `/api/ready`, `/api/metrics` и статические ресурсы не требуют ingress-заголовков.
После проверки секрет удаляется до обработчиков и development BFF rewrite.
Серверный Sentry исключает ingress-секрет из сбора HTTP-заголовков.
Origin, cookie и права Symfony проверяются отдельно.

Серверный адаптер Next.js читает проверенный IP текущего запроса и передаёт Symfony
единственный `X-Forwarded-For`, создавая заголовки заново. Исходные клиентские
forwarding-заголовки, `X-EventHub-Client-IP` и ingress-секрет в этот запрос не входят.
Некорректный или отсутствующий IP останавливает вызов без общего запасного источника.
В Compose API доверяет только адресам `proxy` и `frontend` через список
`TRUSTED_PROXY_HOST=proxy,frontend`; при каждом HTTP-запросе имена разрешаются заново,
ошибка разрешения не добавляет доверенных адресов. Не заменяйте список всей подсетью.
При отдельном развёртывании настройте разрешённые прокси в `SYMFONY_TRUSTED_PROXIES`
или `TRUSTED_PROXY_HOST` и сохраните запрет прямого доступа к Next.js/API.
Лимиты Symfony для источника и автора независимы: смена адреса не обходит лимит автора.

Для ручного `next dev` нужен такой же локальный Nginx с тем же серверным секретом.
Прямой доступ к страницам и participant API без него намеренно отклоняется.
Штатный Playwright (`npm run test:e2e`, включая catalog и standalone) запускает
локальную HTTP-фикстуру ingress на Node.js со случайным серверным секретом.
Docker для неё не нужен: runner не создаёт контейнеры, сети и публикации Docker.
Ingress и внутренний Next.js слушают только loopback. Публичные порты —
`FRONT_PORT` (3000 по умолчанию) и 3101 для каталога; внутренние выбираются автоматически.
Если 3000 занят, задайте `FRONT_PORT=3301`. Фикстура заменяет клиентские source/secret
и forwarding-заголовки, сохраняет Host и Origin, удаляет `X-Middleware-Subrequest`.
Прямой Next.js без секрета отклоняет запросы; флага отключения защиты нет.
Это тест HTTP-сценариев, без HMR WebSocket и без доказательства поведения Nginx.

`bash scripts/run-registration-acceptance.sh --check` выполняет только статический
разбор Compose. Полная приёмка с реальным Symfony/PostgreSQL, почтой и Nginx
доступна через `--isolated-docker` только на выделенном хосте или CI.
Этот режим создаёт и удаляет сеть Docker; не запускайте его на рабочем ПК с Cisco VPN.
На хост публикуются только ingress и Mailpit, временный секрет создаёт runner;
cleanup сессии также идёт через ingress. Переиспользование имён проекта/сети запрещено.
Delivery-harness в `docker-compose.test.yml` открывает SSR через внутренний `http://proxy`;
скрипты `check-event-delivery.sh` и `check-programme-delivery.sh` создают секрет до старта.

## Проверки

Статическая проверка использует файлы `.env.example` из репозитория:

```bash
bash scripts/check-participant-ingress.sh
```

По умолчанию скрипт вызывает только `docker compose config`: проверяет три конфигурации,
отсутствие host ports у frontend/API и передачу одного серверного секрета. Вывод
конфигурации и секретов подавляется. Docker daemon, DNS и HTTP не используются.
Это не успешная интеграционная проверка.

Чистые локальные проверки логики заголовков и защиты:

```bash
cd frontend
node --test tools/test-ingress-headers.test.mjs
npm run test:unit -- src/proxy/participant-ingress.unit.test.ts src/proxy/inject-headers.unit.test.ts
npm run test:unit -- src/server/participant-source.unit.test.ts
```

Отдельная живая проверка на выделенном Docker-хосте или CI:

```bash
bash scripts/check-participant-ingress.sh --isolated-docker
```

Нужны Docker Compose с `extends`/`!override`, Node.js 24 и npm.
Только этот явный режим создаёт уникальный Compose-проект, сеть, cache volume и случайный localhost-порт
Nginx. Настоящие Nginx и Next.js используют конфигурацию сервисов приложения через
`extends`; API — наблюдаемый HTTP-двойник для проверки фактических вызовов.
Playwright проверяет отсутствие публикаций frontend/API, прямые запросы внутри сети
без секрета и с подставленным секретом, замену клиентских ingress-заголовков,
успешный запрос кода и независимый отказ Origin до API.
После проверки скрипт удаляет только свой проект и том. Действующий стенд не перезапускается.

Это целевая проверка границы Nginx → Next.js с HTTP-двойником API. Она не доказывает
доставку письма, работу Identity Symfony или независимость лимитов реального развёртывания.
Локальный `participant-source.unit.test.ts` проверяет Proxy → обработчик → generated SDK
на синтетических заголовках, а backend `ParticipantSourceTest` — определение источника
и отдельные лимиты реальным listener/RateLimiter без БД (блокировки в памяти).
Сквозной прогон с настоящими Nginx/Symfony/PostgreSQL и нагрузка через сайт остаются
условием приёмки на выделенном хосте; эти локальные проверки их не заменяют.
