# eventhub-generated-client Specification

## Purpose

Получать клиент EventHub из того же backend-контракта и воспроизводимо обнаруживать расхождения между API, схемами и generated-кодом.

## Requirements

### Requirement: One contract for generated clients
Продуктовый клиент SHALL генерироваться из зафиксированного backend-артефакта OpenAPI 3.2.0 той же ревизии. Frontend SHALL не поддерживать независимо редактируемую копию контракта EventHub. Тестовый Petstore SHALL оставаться изолированным примером.

#### Scenario: Offline generation from a revision
- **WHEN** разработчик генерирует клиент из checkout без запущенного backend
- **THEN** используются зафиксированный экспорт и его ссылки, а типы, схемы и операции относятся к EventHub данной ревизии

### Requirement: Generated output remains reproducible
Проверка SHALL обнаруживать устаревшие, новые, удалённые или вручную изменённые generated-файлы. Повтор генерации SHALL давать тот же результат при неизменных исходниках и зависимостях.

#### Scenario: Schema changes but client does not
- **WHEN** backend-артефакт изменился, а generated-клиент не обновлён
- **THEN** проверка актуальности завершается ошибкой и требует включить результат генерации в изменение

#### Scenario: Unchanged contract regenerated
- **WHEN** полный конвейер генерации выполнен дважды по неизменному экспорту
- **THEN** публичные типы, клиент, runtime-схемы и вспомогательные файлы не изменяются

### Requirement: Single command regenerates the backend and frontend contract
Из корня подготовленного проекта SHALL быть доступна команда `make api-gen`: экспорт актуального Symfony-контракта → проверка OpenAPI → генерация frontend-клиента, типов, runtime-схем и вспомогательных файлов → TypeScript. Команда SHALL использовать контейнерные PHP и Node проекта без ручного переноса схемы.

#### Scenario: Regenerate after changing the backend
- **WHEN** разработчик меняет описание реализованного API в Symfony и запускает `make api-gen` с установленными зависимостями
- **THEN** backend-артефакт и frontend generated-файлы обновляются одной командой, схема проходит проверку и TypeScript завершается успешно

#### Scenario: Generate without running services
- **WHEN** зависимости установлены, но HTTP-серверы и внешние сервисы не запущены
- **THEN** генерация выполняется без их запуска, не устанавливает зависимости, не применяет миграции и не обращается к бизнес-данным

#### Scenario: A pipeline stage fails
- **WHEN** экспорт, проверка схемы, генерация или TypeScript завершается ошибкой
- **THEN** корневая команда возвращает ненулевой код, указывает ошибку этапа и не запускает последующие этапы

### Requirement: Generated client preserves HTTP behavior
Клиент SHALL правильно передавать пути, параметры и тела реализованных операций и различать их документированные ответы. Поддержка идемпотентных заголовков, ответов без тела и CSV SHALL проверяться при реализации соответствующих операций по общему backend-контракту. Отдельный EventHub compatibility pipeline SHALL NOT требоваться. Приватные вызовы сайта SHALL использовать серверный адаптер с Bearer без выдачи токена браузерному коду.

#### Scenario: Connected client and server adapter
- **WHEN** публичный или защищённый сценарий сайта использует сгенерированную операцию с реальным API
- **THEN** путь не дублирует `/api/v1`, защищённый запрос использует серверную сессию, а результат соответствует контракту

#### Scenario: CSV or empty response
- **WHEN** реализована разрешённая операция, возвращающая CSV либо HTTP 204
- **THEN** CSV сохраняет байты и заголовки файла, а ответ без тела не разбирается как JSON

### Requirement: Provider and consumer checks gate delivery
Поставка SHALL проверять актуальность backend-экспорта, его валидность, соответствие реальным HTTP-ответам, актуальность generated-клиента и runtime-тесты API-пакета. Успех одного этапа SHALL не подменять остальные.

#### Scenario: Generated client runtime checks fail
- **WHEN** runtime-тесты `@repo/api` завершаются ошибкой
- **THEN** `make api-check` возвращает ненулевой код, даже если экспорт, генерация и TypeScript прошли успешно

#### Scenario: Drift on either side
- **WHEN** backend меняет HTTP-ответ без обновления экспорта либо frontend использует устаревший generated-код
- **THEN** соответствующий этап проверки останавливает выпуск с причиной расхождения
