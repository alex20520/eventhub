# EventHub API

Symfony 8.1, PHP 8.5, PostgreSQL, Doctrine ORM. Для локального запуска используется Compose из корня репозитория.

```bash
docker compose -f docker-compose.yml -f docker-compose.app.yml up -d postgres api
docker compose -f docker-compose.yml -f docker-compose.app.yml exec api composer install
docker compose -f docker-compose.yml -f docker-compose.app.yml exec api php bin/console doctrine:migrations:migrate --no-interaction
```

Команды выполняются из родительского каталога. Порт API — 8000 по умолчанию, меняется через API_PORT.

- `GET /health` — доступность приложения.
- `GET /ready` — проверка соединения с PostgreSQL; HTTP 503 при недоступной БД.

Схему PostgreSQL меняют миграции Doctrine в migrations/. Тестовые мероприятия сюда напрямую не добавляются: источник контента — Битрикс.

ORM Entity `App\Event\Entity\Event` сопоставлена с существующей таблицей `event_content`.
Её подключение сохраняет таблицу и данные; новая миграция для этого перехода не нужна.
`EventRepository` загружает и сохраняет сущности через ORM, а `SyncEvents` управляет
транзакцией и общим `flush()`. OutputDTO остаются отдельным публичным контрактом.

При расширении функциональности измените mapping Entity и создайте миграцию:

```bash
docker compose -f docker-compose.yml -f docker-compose.app.yml exec api php bin/console make:migration --no-interaction
# Проверьте сгенерированные up/down перед применением.
docker compose -f docker-compose.yml -f docker-compose.app.yml exec api php bin/console doctrine:migrations:migrate --no-interaction
docker compose -f docker-compose.yml -f docker-compose.app.yml exec api php bin/console doctrine:schema:validate
```

Миграции коммитятся вместе с изменением Entity. `doctrine:schema:update` для изменения
базы не используется. MakerBundle установлен в dev-зависимостях; существующие миграции
и ограничения БД сохраняются. При добавлении нового модуля зарегистрируйте его
`Entity` namespace в `config/packages/doctrine.yaml`.

`php bin/console app:events:sync` получает контент из BITRIX_API_URL, проверяет контракт версии 1 и транзакционно обновляет event_content по sourceId. Интеграционный секрет — BITRIX_API_SECRET. Невалидный ответ или ошибка источника завершают команду с кодом 1, не меняя сохранённый контент. Повторный импорт не создаёт дубликаты.

`GET /api/v1/events/{sourceId}` возвращает schemaVersion=1 и event; неизвестный sourceId — HTTP 404. `php bin/phpunit` проверяет контракт и HTTP API. Запускайте после bootstrap: HTTP-тесты читают импортированное из Битрикса тестовое мероприятие с sourceId=1, не записывая контент напрямую в PostgreSQL.

Для читаемого отчёта выполните `php bin/phpunit --testdox`: классы и методы снабжены
русскими `#[TestDox(...)]`, варианты невалидных данных имеют отдельные названия.
Описание теста задаёт проверяемое поведение, а его выполнение определяется
`assert...`, `expectException` и входными данными. TestDox не добавляет проверок
и не подтверждает сценарии, которых нет в assertions.

## OpenAPI

Backend владеет описанием реализованных операций: маршруты Symfony, response DTO и PHP-атрибуты являются источником экспорта. `GET /api/doc.json` отдаёт актуальное описание без запуска отдельного документационного сервера. Плановые бизнес-операции в него не добавляются. Нормализованный результат фиксируется в `openapi/eventhub.yaml`; его обновление и изменение API включаются в одну ревизию. `app:openapi:export --check` сравнивает файл с новым экспортом и обнаруживает ручной или устаревший артефакт.

Описание операций вынесено в собственные атрибуты модуля: `Event/Documentation/GetEventDocumentation.php` содержит параметры, ответы и требования авторизации `getEvent`. Контроллер подключает `#[GetEventDocumentation]` рядом с `#[Route]`; схемы полей остаются в OutputDTO.

Экспорт OpenAPI 3.2.0 из корня репозитория (HTTP-сервер и PostgreSQL не нужны):

```bash
docker compose -f docker-compose.yml -f docker-compose.app.yml run --rm --no-deps api \
  php bin/console app:openapi:export

# Проверка без изменения файла; при расхождении код выхода 1.
docker compose -f docker-compose.yml -f docker-compose.app.yml run --rm --no-deps api \
  php bin/console app:openapi:export --check
```

Зафиксированные версии инструментов: PHP 8.5, Symfony 8.1, NelmioApiDocBundle 5.14.0, swagger-php 7.8.0 и Symfony Serializer 8.1.11. Точные зависимости определяются `composer.lock`; версия OpenAPI задаётся в `config/packages/nelmio_api_doc.yaml` и не подменяется при обработке.

Проверки используют только реальный `openapi/eventhub.yaml`: актуальность экспорта,
Redocly, совпадение продуктовых маршрутов и методов с описанием и генерацию Kubb.
Из корня подготовленного проекта весь набор запускается через `make api-check`.
Он также включает backend PHPUnit с PostgreSQL и runtime-тесты `@repo/api`.
Проверка покрытия объединяет методы отдельных маршрутов одного пути и
обнаруживает пропущенный метод независимо от порядка маршрутов.

HTTP-тесты PHPUnit вызывают реальные endpoints. `ApiAssertions::assertJsonResponse`
проверяет явно заданный статус, JSON Content-Type и тело через dev-пакет
`opis/json-schema` в режиме `CompliantValidator` по JSON Schema 2020-12.
JSON декодируется с сохранением объектов, поэтому `{}` отличается от `[]`.
В памяти к backend-экспорту добавляются `$schema` и ссылка на нужный компонент;
версия OpenAPI не меняется и вторая копия контракта не поддерживается.
Opis проверяет JSON Schema, а не весь OpenAPI-документ.

Тесты сервисов используют PostgreSQL и проверяют бизнес-результат, состояние
данных, транзакции и конкурентную запись. Существующие unit-тесты валидации
Bitrix сохранены. Проверки CSV, ответов без тела, прав и идемпотентности
добавляются вместе с соответствующими функциями.

Общее правило завершения feature API, ошибки групповой регистрации и статусы бизнес-политик закреплены в [docs/api-contract-delivery.md](../docs/api-contract-delivery.md).

Новый feature-тест наследуется от `WebTestCase`, подключает `App\Tests\Contract\ApiAssertions` и после реального `$client->request()` явно указывает ожидаемый статус и схему:

```php
$this->assertJsonResponse($client->getResponse(), 200, 'EventResponse');
```

После проверки формы ответа добавьте assertions бизнес-результата. Для сервиса
используйте `KernelTestCase`; гонки и транзакции проверяйте на PostgreSQL.
Новые инструменты и дополнительные конфиги для каждого endpoint не нужны.
Проверяются реальные Symfony Response и тестовая БД; Next.js и сгенерированные
моки не участвуют. Успех и каждый применимый отказ добавляются в тест одновременно
с операцией и её описанием.
