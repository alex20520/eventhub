# Пособие по тестам backend EventHub

Это практическая инструкция для текущего проекта: PHP 8.5, Symfony 8.1,
Doctrine ORM, PostgreSQL и PHPUnit. Она поможет запустить проверки, понять
результат и написать тест для новой функции.

Существующие сценарии перечислены в [каталоге тестов](backend-tests-catalog.md).
Устройство приложения описано в [обзоре архитектуры](backend-architecture-overview.md).

## Содержание

1. [Подготовить окружение](#1-подготовить-окружение).
2. [Запустить нужные тесты](#2-запустить-нужные-тесты).
3. [Прочитать тест и отчёт](#3-прочитать-тест-и-отчёт).
4. [Выбрать тип теста](#4-выбрать-тип-теста).
5. [Написать unit-тест](#5-написать-unit-тест).
6. [Написать HTTP-тест](#6-написать-http-тест).
7. [Проверить сервис с ORM и PostgreSQL](#7-проверить-сервис-с-orm-и-postgresql).
8. [Проверить JSON по реальному контракту](#8-проверить-json-по-реальному-контракту).
9. [Подобрать положительные и отрицательные случаи](#9-подобрать-положительные-и-отрицательные-случаи).
10. [Разобрать падение](#10-разобрать-падение).
11. [Добавить тест к новой функции](#11-добавить-тест-к-новой-функции).
12. [Зафиксировать, чем проверено требование](#12-зафиксировать-чем-проверено-требование).

## 1. Подготовить окружение

Все команды в этом пособии выполняются **из корня проекта**, где находится
`Makefile`, а PHP запускается внутри контейнера `api`.

Для первого запуска проекта используется:

```bash
make bootstrap
```

Если проект уже подготовлен, но стенд остановлен:

```bash
make app-up
```

Для запуска приведённых ниже команд через `exec` контейнер `api` должен работать.
Для интеграционных и HTTP-тестов также нужна PostgreSQL с применёнными миграциями.
Тест успешного чтения события использует импортированное из Битрикса событие
с `sourceId=1`.

Зависимости тестов установлены через Composer в `backend/vendor/`:

- PHPUnit запускает тесты и выполняет assertions;
- Symfony предоставляет `WebTestCase`, `KernelTestCase`, BrowserKit и MockHttpClient;
- `opis/json-schema` проверяет JSON по схемам backend-контракта.

**Особенность нашего окружения:** `APP_ENV=test` само по себе не создаёт отдельную
базу. Текущие тесты используют соединение, заданное через `DATABASE_URL` в Compose.
Работайте на разработческом стенде. Тесты импорта изолируют изменения транзакцией,
а тест двух процессов удаляет созданную им запись.

Настройки запуска находятся в [phpunit.dist.xml](../backend/phpunit.dist.xml),
подготовка окружения — в [tests/bootstrap.php](../backend/tests/bootstrap.php).

## 2. Запустить нужные тесты

### Все backend-тесты с понятными описаниями

```bash
docker compose -f docker-compose.yml -f docker-compose.app.yml exec -T api \
  php bin/phpunit --testdox
```

### Один файл

Например, только валидация входящих данных Битрикса:

```bash
docker compose -f docker-compose.yml -f docker-compose.app.yml exec -T api \
  php bin/phpunit tests/Event/Integration/Bitrix/EventDataTest.php --testdox
```

Хотя файл находится в папке `Integration/Bitrix`, сам этот тест — unit-тест:
он наследует `TestCase` и проверяет отдельный класс без запуска ядра и БД.

### Один метод

```bash
docker compose -f docker-compose.yml -f docker-compose.app.yml exec -T api \
  php bin/phpunit --filter testMissingEvent --testdox
```

Фильтр использует техническое имя метода, например `testMissingEvent`, а не
русское описание из `TestDox`.

### Посмотреть список тестов без выполнения

```bash
docker compose -f docker-compose.yml -f docker-compose.app.yml exec -T api \
  php bin/phpunit --list-tests
```

### Полная проверка API перед завершением изменения

```bash
make api-check
```

Она включает актуальность экспорта, lint OpenAPI, соответствие ORM mapping базе,
PHPUnit с PostgreSQL, актуальность generated SDK, TypeScript и runtime-тесты `@repo/api`.
Это более широкая проверка, чем запуск одного тестового файла.

При обычной разработке сначала запускайте тест изменяемого сценария. После
реализации прогоняйте backend-набор, а при изменении API — `make api-check`.

## 3. Прочитать тест и отчёт

У каждого теста есть **условия, действие и ожидаемый результат**.

```text
Условия: неизвестный идентификатор события
Действие: GET /api/v1/events/{sourceId}
Результат: HTTP 404 и JSON с error=event_not_found
```

В коде эти части выглядят так:

```php
// Условия и действие.
$client = self::createClient();
$client->request('GET', '/api/v1/events/not-an-existing-source');

// Ожидаемый результат.
$this->assertJsonResponse($client->getResponse(), 404, 'LegacyEventNotFound');
self::assertJsonStringEqualsJsonString(
    '{"error":"event_not_found"}',
    $client->getResponse()->getContent(),
);
```

Различайте три вещи:

| Элемент | Его роль |
|---|---|
| `testMissingEvent` | Техническое имя тестового метода |
| `#[TestDox('Неизвестный sourceId возвращает 404...')]` | Читаемое описание намерения |
| `assert...` и `expectException` | Реальные проверки результата |

Если написать красивое описание, но проверить только `true`, нужное поведение
останется непроверенным. Поэтому оценивайте не только название, но и assertions.

В отчёте `OK (27 tests, 144 assertions)`:

- `tests` — число выполненных тестовых случаев, включая варианты DataProvider;
- `assertions` — число выполненных проверок;
- это не число покрытых требований ТЗ и не процент покрытия продукта.

Это последний подтверждённый результат текущего набора на момент создания пособия.
После добавления учебных примеров количество тестов изменится.

### Основные assertions

| Вызов | Что проверяет |
|---|---|
| `assertSame($expected, $actual)` | Совпадение значения и типа |
| `assertTrue($value)` | Значение равно `true` |
| `assertNull($value)` | Значение равно `null` |
| `assertNotNull($value)` | Значение не `null` |
| `assertCount(4, $items)` | Количество элементов |
| `assertArrayHasKey('event', $data)` | Наличие ключа |
| `assertStringContainsString('Imported', $output)` | Наличие текста |
| `expectException(SomeException::class)` | Следующий проверяемый вызов должен выбросить исключение |

У `assertSame` первым передаётся ожидаемое значение, вторым — фактическое.
`expectException` ставится **до** вызова, который должен завершиться ошибкой.

## 4. Выбрать тип теста

| Что нужно проверить | Базовый класс | Пример в проекте |
|---|---|---|
| Отдельное правило или класс | `PHPUnit\Framework\TestCase` | [EventDataTest](../backend/tests/Event/Integration/Bitrix/EventDataTest.php) |
| Сервис с контейнером Symfony и БД | `KernelTestCase` | [EventWorkflowsTest](../backend/tests/Event/EventWorkflowsTest.php) |
| Маршрут, HTTP-статус и ответ API | `WebTestCase` | [EventApiTest](../backend/tests/Controller/EventApiTest.php) |
| Гонку независимых процессов | `KernelTestCase` и отдельные процессы | [ConcurrentImportTest](../backend/tests/Event/ConcurrentImportTest.php) |

Наличие MockHttpClient не превращает интеграционный тест в unit-тест:
если настоящий ORM записывает данные в PostgreSQL, интеграция с БД проверяется реально.

Чистое правило удобно проверить unit-тестом. Транзакцию, блокировку и отсутствие
лишних мест проверяйте на PostgreSQL. Для HTTP-поведения вызывайте endpoint через
`WebTestCase`, чтобы проверялись маршрутизация, контроллер, сервис и сериализация.

## 5. Написать unit-тест

Учебный пример для самостоятельного добавления:
`backend/tests/Event/Integration/Bitrix/EventDataLengthTest.php`.

Проверим существующее правило: `sourceId` не должен превышать 100 символов.

```php
<?php

declare(strict_types=1);

namespace App\Tests\Event\Integration\Bitrix;

use App\Event\Integration\Bitrix\EventData;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

#[TestDox('Длина идентификатора события из Битрикса')]
final class EventDataLengthTest extends TestCase
{
    #[DataProvider('sourceIds')]
    #[TestDox('Проверяется граница sourceId: $_dataName')]
    public function testSourceIdLength(string $sourceId, bool $valid): void
    {
        $input = [
            'sourceId' => $sourceId,
            'title' => 'Учебное событие',
            'description' => '',
            'startsAt' => '2026-12-15T18:00:00+03:00',
            'timezone' => 'Europe/Moscow',
            'capacity' => 100,
        ];

        if (!$valid) {
            $this->expectException(\UnexpectedValueException::class);
        }

        $result = EventData::validate($input);

        self::assertSame($sourceId, $result['sourceId']);
    }

    public static function sourceIds(): iterable
    {
        yield '1 символ — допустимо' => ['1', true];
        yield '100 символов — допустимо' => [str_repeat('x', 100), true];
        yield '101 символ — отказ' => [str_repeat('x', 101), false];
    }
}
```

После сохранения файла запустите:

```bash
docker compose -f docker-compose.yml -f docker-compose.app.yml exec -T api \
  php bin/phpunit tests/Event/Integration/Bitrix/EventDataLengthTest.php --testdox
```

Ожидается три случая. У невалидного варианта ожидается исключение; у двух валидных
проверяется сохранённый sourceId.

DataProvider должен быть `public static`. Его варианты готовят входные значения,
а контейнер, БД и состояние приложения подготавливаются в самом тесте или `setUp()`.

## 6. Написать HTTP-тест

Учебный файл: `backend/tests/Controller/EventApiGuideTest.php`.
Эти сценарии уже присутствуют в основном [EventApiTest](../backend/tests/Controller/EventApiTest.php);
пример показывает полный минимальный класс, который можно повторить при обучении.

```php
<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Tests\Contract\ApiAssertions;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

#[TestDox('Учебный пример HTTP-теста события')]
final class EventApiGuideTest extends WebTestCase
{
    use ApiAssertions;

    #[TestDox('Импортированное событие доступно по sourceId')]
    public function testExistingEvent(): void
    {
        $client = self::createClient();
        $client->request('GET', '/api/v1/events/1');

        $this->assertJsonResponse($client->getResponse(), 200, 'EventResponse');

        $data = json_decode($client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('1', $data['event']['sourceId']);
        self::assertSame(1, $data['schemaVersion']);
    }

    #[TestDox('Неизвестное событие возвращает legacy 404')]
    public function testUnknownEvent(): void
    {
        $client = self::createClient();
        $client->request('GET', '/api/v1/events/not-an-existing-source');

        $this->assertJsonResponse($client->getResponse(), 404, 'LegacyEventNotFound');
        self::assertJsonStringEqualsJsonString(
            '{"error":"event_not_found"}',
            $client->getResponse()->getContent(),
        );
    }
}
```

`createClient()` запускает приложение для теста. Запрос проходит через Symfony
kernel и настоящий контроллер; отдельный HTTP-сервер для этого механизма не нужен.
Наши команды используют `exec`, поэтому сам контейнер `api` должен работать.

После проверки формы ответа добавляйте проверку бизнес-результата. Например,
`sourceId` должен соответствовать запросу. Одна JSON Schema подтверждает структуру,
но не правильность выбранного события или расчёта свободных мест.

## 7. Проверить сервис с ORM и PostgreSQL

Учебный файл: `backend/tests/Event/ImportEventGuideTest.php`.

Здесь сеть Битрикса заменяется MockHttpClient, а ORM и PostgreSQL остаются настоящими.

```php
<?php

declare(strict_types=1);

namespace App\Tests\Event;

use App\Event\GetEvent;
use App\Event\Integration\Bitrix\BitrixEventSource;
use App\Event\Repository\EventRepository;
use App\Event\SyncEvents;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class ImportEventGuideTest extends KernelTestCase
{
    #[TestDox('Импорт записывает контент в PostgreSQL')]
    public function testImportPersistsEvent(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        $connection = $container->get(Connection::class);
        $manager = $container->get(EntityManagerInterface::class);
        $sourceId = 'test-guide-'.bin2hex(random_bytes(8));

        $payload = ['schemaVersion' => 1, 'items' => [[
            'sourceId' => $sourceId,
            'title' => 'Учебное событие',
            'description' => '',
            'startsAt' => '2026-12-15T18:00:00+03:00',
            'timezone' => 'Europe/Moscow',
            'capacity' => 100,
        ]]];

        $client = new MockHttpClient(new MockResponse(json_encode($payload, JSON_THROW_ON_ERROR)));
        $source = new BitrixEventSource($client, 'https://bitrix.example.test/events', 'test-secret');
        $service = new SyncEvents(
            $source,
            $container->get(EventRepository::class),
            $manager,
            $container->get(ManagerRegistry::class),
        );

        $connection->beginTransaction();
        try {
            self::assertSame(1, $service->sync());

            $manager->clear();
            $event = $container->get(GetEvent::class)->get($sourceId);

            self::assertNotNull($event);
            self::assertSame('Учебное событие', $event->title);
            self::assertSame(100, $event->capacity);
        } finally {
            if ($connection->isTransactionActive()) {
                $connection->rollBack();
            }
        }
    }
}
```

Важные детали:

- `bootKernel()` позволяет получить реальные сервисы из контейнера;
- `MockHttpClient` возвращает заданный JSON без обращения в сеть;
- контент попадает в БД через сервис импорта;
- `$manager->clear()` убирает управляемые Entity из памяти, чтобы чтение проверило БД;
- внешняя тестовая транзакция откатывается в `finally`;
- сервис импорта управляет своей вложенной транзакцией и `flush()`;
- случайный ID отделяет данные этого теста от контента стенда.

Для проверки настоящего commit и взаимодействия разных соединений нужна другая
организация: внешняя тестовая транзакция не должна скрывать данные от второго
процесса. Так устроен [ConcurrentImportTest](../backend/tests/Event/ConcurrentImportTest.php):
он запускает два процесса и затем удаляет созданную запись.

## 8. Проверить JSON по реальному контракту

В HTTP-тесте подключите `App\Tests\Contract\ApiAssertions`, вызовите реальный
маршрут и укажите ожидаемый статус и имя компонента канонического экспорта:

```php
$client->request('GET', '/api/v1/events/1');
$this->assertJsonResponse($client->getResponse(), 200, 'EventResponse');
```

Helper проверяет статус и `application/json`, затем передаёт тело в Opis для
валидации по JSON Schema из `backend/openapi/eventhub.yaml`. Он сохраняет
локальные ссылки и различает JSON-объекты и массивы. Сам OpenAPI-документ
полностью через Opis не валидируется. Схема задаётся явно; отдельно проверяйте
конкретные значения ответа и состояние данных, важные для сценария.

При добавлении поля или операции обновите OutputDTO, описание операции,
выполните `make api-gen` и добавьте реальные HTTP-тесты и тесты сервиса с
PostgreSQL. Для новой ошибки укажите её ожидаемый статус и схему.

CSV, HTTP 204, авторизация и идемпотентность получают проверки вместе с
реализующими их функциями. Отдельная compatibility-схема и заранее написанные
helpers для будущих ответов не поддерживаются. Существующие unit-тесты
валидации входных данных сохраняются.

## 9. Подобрать положительные и отрицательные случаи

Для нового правила обычно полезны:

1. Корректные данные и успешный результат.
2. Ожидаемый отказ при нарушении правила.
3. Точная граница: например, 100 и 101 символ.
4. Повтор операции, если возможны retry или повторный запрос.
5. Сохранность прежнего состояния при отказе.

Для изменения записи недостаточно проверить только HTTP 200. Проверьте новое
состояние через чтение сервиса или БД и отсутствие лишних побочных эффектов.

Для ошибки также важно состояние: что осталось в БД, освободилось ли место,
появилась ли повторная оплата. Проверка одного исключения этого не доказывает.

Для временных правил используйте контролируемое время в сервисе. Ожидание
реальных 15 минут замедляет и делает тест нестабильным. Когда такие сценарии
будут реализованы, их тесты должны отдельно проверять точки до границы, на ней
и после неё по согласованному бизнес-правилу.

## 10. Разобрать падение

### Неверный статус

Сообщение `Unexpected HTTP status` означает, что фактический статус не совпал
с ожидаемым. Посмотрите тело ответа, затем причину в
`backend/var/log/test.log`, если лог-файл создан текущим окружением.

Не меняйте ожидаемый 200 на 500 только ради зелёного теста. Сначала выясните,
должен ли сценарий завершаться успехом или бизнес-отказом.

### Ошибка схемы JSON

Сообщение `JSON violates EventResponse` содержит детали Opis, включая путь
проблемного поля. Проверьте:

1. Какое значение вернул backend.
2. Какая схема указана в тесте.
3. Соответствует ли OutputDTO ожидаемому контракту.
4. Актуален ли экспорт.

После намеренного изменения API обновите экспорт и SDK:

```bash
make api-gen
make api-check
```

Сгенерированные файлы обновляются генератором вместе с источником изменения.

### Событие sourceId=1 не найдено

Проверьте, подготовлен ли стенд и прошёл ли импорт из Битрикса. На подготовленном
стенде доступна команда:

```bash
make sync
```

Не создавайте обходную запись SQL ради прохождения HTTP-теста: источник контента
по требованиям проекта — Битрикс.

### Ошибка соединения с БД

Посмотрите состояние контейнеров:

```bash
docker compose -f docker-compose.yml -f docker-compose.app.yml ps
```

Проверьте применённые миграции и ORM mapping. Настройки подключения находятся
в окружении контейнера; не помещайте секреты в код теста или отчёт.

### Вместо ошибки assertion возникло исключение

В выводе PHPUnit обычно `F` означает несовпадение ожидаемого результата,
а `E` — ошибку выполнения. Читайте класс исключения и строку стека.
В `phpunit.dist.xml` включён отказ при warnings, notices и deprecations:
такие сообщения тоже требуют разбора.

## 11. Добавить тест к новой функции

Рабочая последовательность:

1. Сформулируйте требование: что должно произойти при конкретных условиях.
2. Выберите уровень проверки: отдельное правило, сервис с БД или HTTP.
3. Создайте файл с окончанием `Test.php` в `backend/tests/` и соответствующим namespace `App\Tests\...`.
4. Напишите понятное имя метода и `#[TestDox]`.
5. Подготовьте данные через предусмотренный путь приложения.
6. Вызовите реальный проверяемый класс, сервис или endpoint.
7. Проверьте результат и важное состояние после операции.
8. Запустите конкретный тест; при разработке нового поведения убедитесь, что он обнаруживает его отсутствие.
9. Реализуйте поведение и повторите проверку.
10. Прогоните существующие backend-тесты; для API-изменения выполните `make api-check`.
11. Обновите описание проверок и связь с требованием.

Тестируйте наблюдаемое поведение. Проверка «метод вызван ровно один раз» уместна,
когда именно это важно для контракта зависимости. Для регистрации гораздо
существеннее проверить число сохранённых мест, чем порядок внутренних вызовов.

Unit-тесты удобно запускать часто. PostgreSQL-тесты оставляйте для свойств,
которые зависят от настоящих транзакций, ограничений и блокировок.

## 12. Зафиксировать, чем проверено требование

Для сопровождения нужна связь:

```text
Требование → сценарий → тест/проверка → фактический запуск → результат
```

Пример формата записи:

| Поле | Что указать |
|---|---|
| Требование | Одно сформулированное бизнес-правило или техническое обязательство |
| Условия | Данные, роль пользователя, состояние события, время, внешний сбой |
| Действие | Запрос API или вызов сценария |
| Ожидаемый результат | Статус, данные, состояние БД и необходимые побочные эффекты |
| Проверка | Ссылка на файл и метод либо ручной/нагрузочный сценарий |
| Запуск | Команда, окружение и дата |
| Результат | Пройдено, не пройдено, частично или не проверено |

Созданный тест без фактического запуска ещё не подтверждает результат.
Успех тестов импорта не доказывает готовность регистрации и оплаты.
Конкурентный импорт одного sourceId не доказывает отсутствие перепродажи мест.

Матрица требований находится в
[планировании](../planning/EventHub%20—%20матрица%20трассировки.md),
текущий перечень backend-проверок — в [каталоге](backend-tests-catalog.md).

Полный набор на момент обновления пособия: **27 тестов, 144 assertions**.
Учебные классы из разделов 5–7 приведены для обучения; они не добавлены в основной
каталог `backend/tests/` автоматически. Папка `documents/` исключена из Git.
