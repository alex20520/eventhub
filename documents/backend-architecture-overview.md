# Обзор архитектуры backend EventHub

Сейчас backend — **модульный монолит Symfony**. В нём реализованы чтение события, импорт из Битрикса и служебные проверки. Хранение работает через Doctrine ORM, публичные ответы формируются через OutputDTO.

Вот актуальная структура основного кода:

```text
backend/
├── public/index.php                      # Вход HTTP-запросов
├── bin/console                           # Вход консольных команд
├── src/
│   ├── Kernel.php                        # Запуск Symfony
│   │
│   ├── Controller/
│   │   ├── EventController.php            # HTTP API события
│   │   └── HealthController.php           # /health и /ready
│   │
│   ├── Command/
│   │   ├── SyncEventsCommand.php          # Запуск импорта
│   │   └── ExportOpenApiCommand.php       # Экспорт контракта
│   │
│   ├── Event/                            # Модуль мероприятий
│   │   ├── GetEvent.php                   # Сценарий чтения
│   │   ├── SyncEvents.php                 # Сценарий импорта
│   │   ├── EventContent.php               # Внутренний снимок данных
│   │   │
│   │   ├── Documentation/
│   │   │   └── GetEventDocumentation.php  # Описание операции OpenAPI
│   │   │
│   │   ├── Entity/
│   │   │   └── Event.php                  # ORM-сущность
│   │   │
│   │   ├── Repository/
│   │   │   └── EventRepository.php        # Загрузка и сохранение
│   │   │
│   │   ├── Integration/Bitrix/
│   │   │   ├── BitrixEventSource.php      # HTTP-клиент Битрикса
│   │   │   └── EventData.php              # Валидация данных источника
│   │   │
│   │   └── DTO/Output/
│   │       ├── EventOutputDTO.php         # Публичные поля события
│   │       ├── EventResponseOutputDTO.php # Обёртка успешного ответа
│   │       └── EventNotFoundOutputDTO.php # Тело ошибки 404
│   │
│   └── Health/
│       ├── CheckReadiness.php             # Проверка готовности
│       └── DatabaseHealthRepository.php   # Проверка соединения с БД
│
├── config/                               # Настройки компонентов
├── migrations/                           # Изменения схемы БД
├── openapi/eventhub.yaml                  # Экспортированный контракт
└── tests/                                # Автоматические проверки
```

## 1. Как Symfony запускает приложение

[public/index.php](../backend/public/index.php) — точка входа HTTP-запроса. Он подключает Symfony Runtime и создаёт `Kernel`.

[Kernel.php](../backend/src/Kernel.php) запускает приложение с выбранным окружением: `dev`, `test` или `prod`. Symfony загружает конфигурацию, компоненты, маршруты и контейнер сервисов.

`bin/console` запускает то же приложение для консольных команд.

## 2. Контроллер события — работа с HTTP

[EventController.php](../backend/src/Controller/EventController.php) обслуживает:

```text
GET /api/v1/events/{sourceId}
```

В нём происходит следующее:

1. Symfony передаёт `sourceId` из URL.
2. Контроллер вызывает `GetEvent`.
3. Если результат отсутствует — возвращает `404` с `EventNotFoundOutputDTO`.
4. Если событие найдено — создаёт выходные DTO и возвращает `200`.

В контроллере находятся:

- `#[Route]` — реальный маршрут Symfony;
- `#[GetEventDocumentation]` — подключение описания операции OpenAPI.

Подробное описание находится в [GetEventDocumentation.php](../backend/src/Event/Documentation/GetEventDocumentation.php). Это собственный PHP-атрибут, наследующий OpenAPI `Get`: он задаёт `operationId`, параметры, требования авторизации и ссылки на DTO успешного ответа и ошибки.

Контроллер отвечает за HTTP-статус и формирование ответа. Обращения к ORM в нём нет.

## 3. Сервис получения события

[GetEvent.php](../backend/src/Event/GetEvent.php) — сервис конкретного сценария.

Сейчас он небольшой:

```php
public function get(string $sourceId): ?EventContent
{
    return $this->events->findBySourceId($sourceId);
}
```

Он предоставляет контроллеру операцию «получить событие». Результат — внутренний снимок `EventContent` либо `null`.

Класс является сервисом Symfony благодаря настройкам контейнера. Отдельная папка `Service/` для этого не нужна.

## 4. Репозиторий — загрузка и сохранение

[EventRepository.php](../backend/src/Event/Repository/EventRepository.php) наследуется от Doctrine `ServiceEntityRepository`.

В нём два основных метода:

| Метод | Что делает |
|---|---|
| `findBySourceId()` | Находит ORM Entity и возвращает её данные как `EventContent` |
| `save()` | Создаёт новую Entity либо обновляет существующую |

При сохранении репозиторий:

1. Проверяет наличие активной транзакции.
2. Ищет событие с блокировкой `PESSIMISTIC_WRITE`.
3. Для нового события вызывает `persist()`.
4. Для существующего вызывает `updateContent()`.

**`persist()` не означает немедленный INSERT.** Репозиторий подготавливает изменения, а общий `flush()` выполняется на уровне сценария импорта.

## 5. Entity — объект, который хранится в БД

[Entity/Event.php](../backend/src/Event/Entity/Event.php) описывает соответствие PHP-объекта таблице `event_content`.

Например:

```php
#[ORM\Id]
#[ORM\Column(name: 'source_id', type: Types::STRING, length: 100)]
private string $sourceId;
```

Это сообщает Doctrine, что свойство `sourceId` соответствует первичному ключу `source_id`.

В Entity находятся:

- поля события;
- время последнего импорта `importedAt`;
- `updateContent()` — обновление данных с запретом менять `sourceId`;
- `toContent()` — создание внутреннего снимка данных.

**ORM-атрибуты описывают хранение. Symfony Validator они не запускают.**

## 6. Зачем отдельно нужен EventContent

[EventContent.php](../backend/src/Event/EventContent.php) — неизменяемый внутренний объект с данными события.

Он используется между интеграцией, сервисами и репозиторием. В нём:

- дата имеет тип `DateTimeImmutable`;
- нет ORM-атрибутов;
- нет OpenAPI-атрибутов;
- нет HTTP-статусов и настроек сериализации.

Различие трёх объектов такое:

| Объект | Задача |
|---|---|
| `Entity\Event` | Хранение и отслеживание изменений через ORM |
| `EventContent` | Передача данных внутри backend |
| `EventOutputDTO` | Публичное представление события в API |

## 7. Получение данных из Битрикса

[BitrixEventSource.php](../backend/src/Event/Integration/Bitrix/BitrixEventSource.php) отвечает за протокол внешнего источника.

Он:

1. Получает URL и секрет из переменных окружения.
2. Выполняет GET-запрос через Symfony HttpClient.
3. Передаёт секрет в `X-Integration-Secret`.
4. Ограничивает время запроса и отключает перенаправления.
5. Проверяет `schemaVersion` и наличие списка `items`.
6. Валидирует каждый элемент.
7. Возвращает список объектов `EventContent`.

Здесь JSON ответа разбирается методом HttpClient `toArray()`. Symfony Serializer для этого участка не используется.

## 8. Где находятся правила и запуск валидации

[EventData.php](../backend/src/Event/Integration/Bitrix/EventData.php) проверяет данные одного события.

Правила сейчас такие:

| Поле | Проверка |
|---|---|
| `sourceId` | Непустая строка, максимум 100 символов |
| `title` | Непустая строка после проверки с `trim` |
| `description` | Строка, допускается пустая |
| `startsAt` | Дата в формате RFC3339 |
| `timezone` | Известный идентификатор часового пояса |
| `capacity` | Целое число ≥ 0 |

**Сам запуск проверки** находится здесь:

```php
$violations = Validation::createValidator()->validate(
    $item,
    new Assert\Collection(/* правила */),
);
```

Если найдены нарушения — выбрасывается исключение. Невалидные данные не доходят до сохранения.

Сейчас это программно заданные ограничения `Assert\Collection`. Атрибутов `#[Assert\...]` на Entity или OutputDTO нет.

## 9. Сервис импорта — порядок действий и транзакция

[SyncEvents.php](../backend/src/Event/SyncEvents.php) управляет всем сценарием импорта.

Последовательность:

1. Получить и проверить весь набор из Битрикса.
2. При повторении `sourceId` оставить последний вариант его данных.
3. Упорядочить события для последовательного получения блокировок.
4. Открыть ORM-транзакцию.
5. Передать события в репозиторий.
6. Выполнить общий `flush()` и commit.

Транзакцией управляет:

```php
$this->entityManager->wrapInTransaction(...);
```

Этот метод выполняет `flush()` перед commit.

При ошибке записи весь набор откатывается. Закрытый после ошибки EntityManager сбрасывается. При конфликте одновременного создания нового события выполняется одна повторная попытка всего проверенного набора.

Запрос к Битриксу и валидация проходят **до начала транзакции**, чтобы во время ожидания сети не удерживать блокировки БД.

## 10. Консольная команда импорта

[SyncEventsCommand.php](../backend/src/Command/SyncEventsCommand.php) регистрирует:

```bash
php bin/console app:events:sync
```

Она вызывает `SyncEvents`, выводит количество обработанных событий и возвращает код завершения.

При ошибке печатает безопасное сообщение без секрета и содержимого внешнего ответа. SQL и логики импорта внутри команды нет.

## 11. OutputDTO и Serializer

В `DTO/Output/` находятся три публичные структуры:

- [EventOutputDTO.php](../backend/src/Event/DTO/Output/EventOutputDTO.php) — поля события. Метод `fromEvent()` преобразует `EventContent`, включая дату в строку RFC3339.
- [EventResponseOutputDTO.php](../backend/src/Event/DTO/Output/EventResponseOutputDTO.php) — обёртка с `schemaVersion` и `event`.
- [EventNotFoundOutputDTO.php](../backend/src/Event/DTO/Output/EventNotFoundOutputDTO.php) — `{ "error": "event_not_found" }`.

Вызов контроллера:

```php
$this->json($outputDTO);
```

использует Symfony Serializer, который превращает публичные свойства DTO в JSON.

Таким образом, Entity напрямую в API не сериализуется. Например, внутреннее поле `importedAt` в публичный ответ не попадает.

`DTO/Input/` пока отсутствует: реализованных операций с телом запроса ещё нет.

## 12. Генерация OpenAPI

[ExportOpenApiCommand.php](../backend/src/Command/ExportOpenApiCommand.php) вызывает Nelmio и сохраняет описание в [openapi/eventhub.yaml](../backend/openapi/eventhub.yaml).

Источники описания:

```text
Маршруты контроллера + атрибут GetEventDocumentation
              +
Типы и OpenAPI-атрибуты OutputDTO
              ↓
            Nelmio
              ↓
      openapi/eventhub.yaml
```

Режим `--check` сравнивает сохранённый файл со свежим экспортом.

Класс атрибута находится в `Event/Documentation/`. Он подключается к методу контроллера одной строкой `#[GetEventDocumentation]`. Nelmio читает описание этого атрибута вместе со схемами DTO; подробные параметры операции вынесены из контроллера.

Имена схем OpenAPI закреплены явно. Поэтому PHP-класс называется `EventOutputDTO`, а публичная схема продолжает называться `EventView`.

Разные атрибуты здесь имеют разные обязанности:

| Атрибуты | За что отвечают |
|---|---|
| `#[ORM\...]` | Соответствие объектов и БД |
| `#[Assert\...]` | Правила проверки значений |
| `#[OA\...]` | Описание HTTP-контракта |

## 13. Проверка работоспособности

[HealthController.php](../backend/src/Controller/HealthController.php) обслуживает два маршрута:

- `/health` — приложение способно обработать запрос;
- `/ready` — приложение может работать с БД.

Для `/ready` вызывается [CheckReadiness.php](../backend/src/Health/CheckReadiness.php). Он обращается к [DatabaseHealthRepository.php](../backend/src/Health/DatabaseHealthRepository.php), который выполняет `SELECT 1` через DBAL.

При недоступной БД контроллер возвращает `503`.

## 14. Конфигурация и миграции

| Файл | Назначение |
|---|---|
| [services.yaml](../backend/config/services.yaml) | Автоматическое подключение сервисов и их зависимостей |
| [routes.yaml](../backend/config/routes.yaml) | Подключение маршрутов из атрибутов контроллеров |
| [doctrine.yaml](../backend/config/packages/doctrine.yaml) | Соединение с PostgreSQL и расположение ORM Entity |
| [doctrine_migrations.yaml](../backend/config/packages/doctrine_migrations.yaml) | Расположение миграций |
| [nelmio_api_doc.yaml](../backend/config/packages/nelmio_api_doc.yaml) | Версия и область OpenAPI |
| [validator.yaml](../backend/config/packages/validator.yaml) | Настройки Validator; правила полей находятся в коде |
| [property_info.yaml](../backend/config/packages/property_info.yaml) | Извлечение информации о свойствах из конструкторов |

[Version20261113000100.php](../backend/migrations/Version20261113000100.php) создаёт таблицу `event_content`, первичный ключ и ограничение `capacity >= 0`.

При новых изменениях схемы процесс остаётся таким:

```text
Изменить Entity → make:migration → проверить миграцию
                                      ↓
                        doctrine:migrations:migrate
```

## 15. Что проверяют тесты

Подробный [каталог проверок](backend-tests-catalog.md) описывает условия, действия
и ожидаемые результаты каждого сценария. В тестах добавлены русские `#[TestDox]`;
команда `php bin/phpunit --testdox` выводит читаемый отчёт. Само поведение проверяют
assertions и `expectException`, а не имя метода или текст TestDox.

| Файл или группа | Что проверяет |
|---|---|
| [EventApiTest.php](../backend/tests/Controller/EventApiTest.php) | Реальные HTTP-ответы 200/404, документацию, `/health`, `/ready` и отказ БД |
| [EventWorkflowsTest.php](../backend/tests/Event/EventWorkflowsTest.php) | Импорт, чтение, обновление, повторяющиеся ID, откат и восстановление после ошибки |
| [ConcurrentImportTest.php](../backend/tests/Event/ConcurrentImportTest.php) | Одновременный импорт одного нового события двумя процессами |
| [EventDataTest.php](../backend/tests/Event/Integration/Bitrix/EventDataTest.php) | Правила валидации данных Битрикса |
| [ExportOpenApiCommandTest.php](../backend/tests/Command/ExportOpenApiCommandTest.php) | Повторяемость экспорта и обнаружение устаревшего файла |
| `tests/Contract/` | Соответствие ответов контракту и покрытие маршрутов |

В `tests/Contract/ApiAssertions.php` находится небольшой набор assertions.
JSON Schema реальных ответов по каноническому экспорту проверяет dev-пакет
`opis/json-schema`, а статус и Content-Type — PHPUnit. Проверки новых форматов
добавляются вместе с соответствующими endpoints. Отдельной compatibility-схемы
и неиспользуемых helpers нет. Это отдельные тестовые проверки; Symfony Validator
по-прежнему проверяет входящие данные Битрикса во время работы приложения.

Два основных пути выполнения сейчас выглядят так:

```text
Чтение:
HTTP → EventController → GetEvent → EventRepository → ORM → PostgreSQL
                                         ↓
                              Entity → EventContent
                                         ↓
                              OutputDTO → Serializer → JSON
```

```text
Импорт:
CLI → SyncEventsCommand → SyncEvents
                             ↓
                    BitrixEventSource
                             ↓
                    EventData / Validator
                             ↓
                       EventContent
                             ↓
            транзакция → Repository → Entity
                             ↓
                       flush → commit
```
