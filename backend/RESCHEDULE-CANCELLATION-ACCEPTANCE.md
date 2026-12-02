# Перенос и отмена: приёмка 4.5

Проверка `add-participant-registration-api`, пункт 4.5. Продуктовый код уже
сохраняет снимок отмены и читает начало под общей блокировкой мероприятия;
изменение закрепляет это поведение проверками. Checkbox OpenSpec не меняется.

`RescheduleCancellationRaceTest` переиспользует `RegistrationFixtures`,
`cancellation-boundary.php` и `orm-concurrent-import.php`. Источник Bitrix
синтетический (`MockHttpClient`), но в обоих процессах работают настоящие
`BitrixEventSource`, `SyncEvents`, контейнерный `ImportEvent` с очередью,
`CancelRegistration` и PostgreSQL. SQL UPDATE вместо переноса не используется.
Оплаченные места и учтённое списание готовятся ORM; шлюз и исполнение возвратов
в этот сценарий не входят.

Проверяются четыре комбинации двух порядков и двух направлений переноса:

| Порядок | Свидетельство блокировки | Результат |
| --- | --- | --- |
| Отмена → импорт | Импорт ожидает PID транзакции отмены в `pg_blocking_pids`; наблюдатель ещё видит confirmed | После commit импорт применяется; следующая отмена сохраняет startsAt и sourceVersion=2 |
| Импорт → отмена | Импорт держит транзакцию после настоящего syncOne; отмена ожидает его PID; наблюдатель ещё видит sourceVersion=1 | После commit ожидавшая отмена использует перенесённое начало и sourceVersion=2 |

В каждом порядке начало меняется с +12 до +48 часов и обратно. Старая отмена
сохраняет весь снимок, исполнителя, точный момент, окно, финансовый ответ и
байты существующего намерения возврата. Повтор возвращает прежнее решение;
сохраняются две отмены, две строки истории и один перенос. Новая отмена даёт
`refund_pending` при +48 часах и `no_refund` при +12 часах. При ожидании порядок
задаётся барьерами и проверкой реального владельца блокировки, без произвольного
ожидания для выбора победителя.

## Изолированный запуск

Команды выполняются из корня подготовленного worktree с backend/vendor и
backend/.env из .env.example. Основной стенд не используется: отдельные проект,
сеть, том PostgreSQL, Mailpit и API без опубликованных портов. Не запускайте
полный run-change-tests.sh или весь PHPUnit для этого пункта.

```bash
export EVENTHUB_TEST_NETWORK=eventhub-reschedule-45
docker compose -p eventhub-reschedule-45 -f docker-compose.test.yml up -d --wait postgres mailpit api
docker compose -p eventhub-reschedule-45 -f docker-compose.test.yml exec -T api php bin/console doctrine:migrations:migrate --no-interaction
docker compose -p eventhub-reschedule-45 -f docker-compose.test.yml exec -T api php bin/phpunit tests/Registration/RescheduleCancellationRaceTest.php --testdox --colors=never
```

Для сверки поясов поменяйте настройки только этих контейнеров. Файл PHP ini
живёт в контейнере; настройка БД действует на новые подключения. API HTTP и
почтовый сценарий используют один PHP ini с America/Los_Angeles.

```bash
docker exec eventhub-reschedule-45-api-1 sh -c 'printf "%s\n" "date.timezone=America/Los_Angeles" > /usr/local/etc/php/conf.d/reschedule-45.ini'
docker exec eventhub-reschedule-45-postgres-1 psql -U eventhub -d eventhub -c "ALTER DATABASE eventhub SET timezone TO 'America/Los_Angeles'"
docker compose -p eventhub-reschedule-45 -f docker-compose.test.yml restart api
docker exec -e MAILER_DSN=smtp://mailpit:1025 eventhub-reschedule-45-api-1 php tests/Fixtures/reschedule-email-acceptance.php
```

Сценарий требует отсутствия чужих pending-писем. Он создаёт собственное
подтверждённое место и Bearer-сессию, импортирует перенос, вызывает настоящий
`DeliverEmail` через SMTP Mailpit и читает письмо через HTTP API Mailpit.
Проверяет тему, адресата, местную дату со сменой календарного дня, смещение и
явный IANA-пояс; затем восемь настоящих HTTP GET Symfony: мероприятие, список,
детали места и группа на ru/en. Для персональных GET проверяет lastReschedule
и no-store. Повтор импорта оставляет один перенос, одно задание и пустую очередь.
Созданные строки БД удаляются в finally; синтетическое письмо остаётся в Mailpit
до удаления стенда. Токен не выводится и не сохраняется.

## Результат 2026-12-02

База worktree: `884dd58` через `git merge --ff-only 884dd58`.
PostgreSQL 18, PHP 8.5.12, PHPUnit 13.4.7; 15 миграций применены успешно.
`RescheduleCancellationRaceTest`: **4 tests, 88 assertions**, все четыре
комбинации прошли.

После смены серверного пояса целевой совместный прогон также прошёл:

```bash
docker compose -p eventhub-reschedule-45 -f docker-compose.test.yml exec -T api php bin/phpunit --filter 'RescheduleCancellationRaceTest|ConcurrentImportTest|CancellationFinancialStateApiTest::testReconciliationThenNoRefundUsesOriginalSnapshotAfterReschedule' --testdox --colors=never --log-junit var/acceptance/reschedule-45-junit.xml
```

Результат: **6 tests, 227 assertions**. Дополнительно прошли `php -l` трёх
затронутых PHP-файлов и `git diff --check`. Локальные свидетельства в worktree:
`backend/var/acceptance/reschedule-45-tests.log`,
`backend/var/acceptance/reschedule-45-junit.xml` и
`backend/var/acceptance/reschedule-45-mailpit.json` (настоящий ответ Mailpit).

Реальное письмо Mailpit `2oSU6J5oUTgLMhpKcjPIZa`, тема
`EventHub event rescheduled`, содержит:

```text
New start: 2030-05-05 08:15 +10 (+10:00) Asia/Vladivostok
```

Все восемь HTTP GET вернули `startsAt=2030-05-05T08:15:00+10:00` и
`timezone=Asia/Vladivostok`, тот же абсолютный момент `2030-05-04T22:15:00Z`.
PHP и PostgreSQL работали в `America/Los_Angeles`; сценарий проверяет обе
настройки перед работой. Повтор импорта нового задания не создал.

Ограничения: экспорт настоящего Bitrix не вызывается, платёжный шлюз не
списывает и не возвращает деньги в этом прогоне; проверены сохранённые факты и
намерения Payment. Браузер и веб-интерфейс остаются за
`verify-eventhub-web-release`. Никаких изменений основного checkout, исключённых
пользовательских файлов, staging или коммита.

Остановить только этот стенд и удалить его тестовые данные:

```bash
docker compose -p eventhub-reschedule-45 -f docker-compose.test.yml --profile registration down -v --remove-orphans
```

После проверки этот стенд удалён: контейнеров, сети и тома PostgreSQL
`eventhub-reschedule-45` не осталось; основной `eventhub-doubles` не затронут.
