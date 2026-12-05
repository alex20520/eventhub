# eventhub-api-contract Specification

## Purpose

Давать сайту и будущему мобильному клиенту одно проверяемое описание продуктового HTTP API EventHub, принадлежащее бэкенду.

## Requirements

### Requirement: Backend-owned versioned OpenAPI
Поставка SHALL содержать воспроизводимый backend-экспорт OpenAPI 3.2.0 для реализованных продуктовых операций с устойчивыми идентификаторами операций, параметрами, телами, ответами, типами содержимого и требованиями авторизации. Описание SHALL соответствовать поставляемой версии API.

#### Scenario: Export the current API
- **WHEN** документация экспортируется из поставляемого backend
- **THEN** артефакт содержит реализованные операции и их схемы, не содержит секретов и не выдаёт запланированные заглушки за работающий API

#### Scenario: Same sources exported twice
- **WHEN** экспорт повторяется при тех же исходниках, зависимостях и конфигурации
- **THEN** получается тот же нормализованный артефакт, пригодный для проверки изменений

### Requirement: Explicit OpenAPI version compatibility
Экспорт и инструменты проверки SHALL сохранять OpenAPI 3.2.0 и смысл используемых схем. Несовместимость SHALL останавливать проверку с диагностикой, без скрытой копии 3.1, потери схем или замены только строки версии.

#### Scenario: Supported contract constructs
- **WHEN** каноническая схема реализованных операций проходит экспорт, Redocly и генерацию Kubb
- **THEN** версия остаётся 3.2.0, операции, обязательные поля, варианты и HTTP-ответы сохраняют исходный смысл

#### Scenario: Unsupported export or validator
- **WHEN** инструмент не поддерживает требуемый контракт
- **THEN** проверка завершается ошибкой и совместимость не объявляется подтверждённой

#### Scenario: Required response properties have defaults
- **WHEN** ответ `getEvent` не содержит обязательного `schemaVersion` либо legacy 404 не содержит `error`
- **THEN** generated Zod отклоняет ответ, даже если в OpenAPI у свойства указан `default`; SDK возвращает `ZodError` либо бросает его при `throwOnError: true`

### Requirement: Consistent event and registration resources
HTTP-контракт SHALL использовать стабильный `sourceId` для адреса события, `eventId` и участников для создания заявки, `groupId` для общей оплаты и ID отдельной записи для отмены. Автор заявки SHALL определяться по сессии, а участники — по именам и email из тела.

#### Scenario: Register and pay for colleagues
- **WHEN** представитель создаёт заявку со списком коллег
- **THEN** ответ содержит `groupId` и ID отдельных мест, общая оплата адресуется группе, а отмена — конкретному месту

#### Scenario: Representative limit differs from seat availability
- **WHEN** у представителя четыре активных места, в заявке ещё два уникальных адреса и на мероприятии свободны 20 мест
- **THEN** `createRegistrationGroup` SHALL возвращать 409 `representative_limit_exceeded` с `error.details.limit = 5` и `error.details.remaining = 1`. Для запроса вне размера 1–5 контракт описывает 422, для нехватки мест — 409 `no_seats` с `details.available`, для ограничения частоты — 429

#### Scenario: Published event
- **WHEN** гость или пользователь с действующей сессией читает опубликованное мероприятие через `getEvent`
- **THEN** API возвращает HTTP 200 с `schemaVersion: 1` и полным `event`. Поле `status` отсутствует

#### Scenario: Unpublished event
- **WHEN** гость или пользователь с действующей сессией читает снятое мероприятие по тому же адресу
- **THEN** API возвращает HTTP 200 с `{"schemaVersion":1,"status":"unpublished"}`. Полный `event` добавляется только пользователю с [правом на детали снятого мероприятия](../event-catalog-api/spec.md#scenario-access-depends-on-an-eligible-seat)

#### Scenario: Unknown event
- **WHEN** гость или пользователь с действующей сессией читает неизвестный `sourceId` через `getEvent`
- **THEN** API возвращает HTTP 404 с `{"error":"event_not_found"}`

### Requirement: Real HTTP responses conform to the contract
HTTP-тесты PHPUnit SHALL вызывать реализованные маршруты Symfony через `WebTestCase`, явно проверять ожидаемый статус и Content-Type и проверять JSON через `opis/json-schema` по соответствующей схеме из `backend/openapi/eventhub.yaml`. Opis SHALL использоваться как валидатор JSON Schema, а не всего OpenAPI-документа.

#### Scenario: Product routes are exported
- **WHEN** запускается проверка покрытия маршрутов
- **THEN** продуктовые пути и методы совпадают с каноническим экспортом

#### Scenario: Separate routes share one product path
- **WHEN** несколько маршрутов Symfony объявляют разные методы одного продуктового пути
- **THEN** проверка объединяет их методы без повторов, учитывает все HTTP-методы OpenAPI и обнаруживает отсутствие любого из них в экспорте независимо от порядка маршрутов

#### Scenario: An endpoint introduces a special response format
- **WHEN** реализуется endpoint со специальными заголовками, CSV или ответом без тела
- **THEN** его реальные HTTP-тесты проверяют соответствующие заголовки, формат или отсутствие тела

#### Scenario: Successful and rejected requests
- **WHEN** выполнены реальные запросы чтения, входа и доступных бизнес-операций, включая ошибки доступа, валидации, мест и ограничения частоты
- **THEN** каждый ответ соответствует своей документированной схеме, а отсутствующий ответ или несовпадение завершает проверку ошибкой

#### Scenario: An implemented response violates its contract
- **WHEN** реальный JSON-ответ теряет обязательное поле, меняет тип либо возвращает статус или Content-Type, отличающийся от ожидаемого тестом
- **THEN** HTTP-тест завершается ошибкой по проверке PHPUnit или Opis

### Requirement: Tests follow implemented functionality
Backend SHALL сохранять один канонический контракт, реальные HTTP-тесты PHPUnit с Opis и тесты сервисов с PostgreSQL. Существующие тесты валидации входных данных SHALL сохраняться. Отдельная compatibility-схема, синтетические ответы и тестовая генерация SDK для будущих endpoints SHALL NOT требоваться или поддерживаться.

#### Scenario: A new feature is implemented
- **WHEN** добавляется бизнес-операция
- **THEN** в одной ревизии расширяются DTO, backend-экспорт, HTTP-тесты успеха и применимых отказов, тесты бизнес-правил и состояния PostgreSQL и продуктовый SDK

#### Scenario: A future endpoint is still unimplemented
- **WHEN** CSV, HTTP 204, авторизация или идемпотентность пока существуют только в плане
- **THEN** для них не создаются отдельная контрактная fixture, фиктивные endpoints или helpers без реального потребителя

#### Scenario: A service writes data
- **WHEN** выполняются тесты сервиса импорта, транзакций или конкурентной записи
- **THEN** они вызывают реальный сервис с PostgreSQL и проверяют бизнес-результат, сохранённые данные и откат; внешние HTTP-интеграции допускают тестовые двойники

### Requirement: API descriptions preserve policy status
Описание HTTP API SHALL отражать подтверждённые правила писем, закрытие платной записи за 15 минут до начала и подтверждение своевременного списания при позднем webhook. Бесплатные заявки SHALL подтверждаться сразу и сохранять доступность до начала при прочих условиях.

#### Scenario: Paid cutoff and gateway capture time
- **WHEN** документируются создание заявки и обработка оплаты
- **THEN** контракт и проверки различают закрытие платной записи за 15 минут, немедленную бесплатную запись до начала, своевременное списание с webhook после начала и полный возврат при списании с начала
