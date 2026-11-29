# Генерация API-клиента

> Тип: справочник · Статус: актуально · Источник истины:
> [`backend/openapi/eventhub.yaml`](../../backend/openapi/eventhub.yaml)

## Главное

- Продуктовый контракт принадлежит backend: его источники — реализованные маршруты Symfony, DTO и PHP-атрибуты.
- Меняйте API и `backend/openapi/eventhub.yaml` одной ревизией. Не редактируйте frontend-копию или `packages/api/codegen/` вручную.
- Каноническая версия — OpenAPI 3.2.0. Не понижайте её и не создавайте скрытую схему 3.1.
- Импортируйте только публичные точки входа `@repo/api`; `codegen/` и `petstore-codegen/` — внутренняя реализация и fixture соответственно.

Сейчас продуктовый контракт содержит реально реализованные публичные операции чтения и авторизации. Для событий локаль `ru|en` — обязательный сегмент пути; фильтры и пагинация остаются query-параметрами.

| Метод | Путь                                 | `operationId` | Ответы                                                |
| ----- | ------------------------------------ | ------------- | ----------------------------------------------------- |
| `GET` | `/api/v1/{locale}/events`            | `listEvents`  | `200 EventCatalogResponse`, `422 ErrorResponse`       |
| `GET` | `/api/v1/{locale}/events/{sourceId}` | `getEvent`    | `200 EventResponse`, legacy `404 LegacyEventNotFound` |

Полный перечень операций и схем — в [`backend/openapi/eventhub.yaml`](../../backend/openapi/eventhub.yaml). Неподдерживаемая или отсутствующая локаль пути не маршрутизируется и возвращает `404`; query `locale` параметром API не является.

Базовый URL клиента — origin backend без `/api/v1`: префикс уже входит в path операции.

## Генерация EventHub

Из корня подготовленного проекта с установленными зависимостями:

```bash
make api-gen
```

Команда экспортирует Symfony-контракт, проверяет OpenAPI, выполняет полный frontend `gen` и TypeScript. HTTP-серверы, внешние сервисы и бизнес-данные для генерации не нужны.

Для генерации только из уже зафиксированного backend-артефакта, из `frontend/`:

```bash
npm --workspace @repo/api run lint:openapi
npm --workspace @repo/api run gen
npm --workspace @repo/api run test
npm run tsc
```

`gen` выполняет:

```text
backend/openapi/eventhub.yaml
    → Redocly lint → Redocly bundle → packages/api/bundled.yaml
    → Kubb: TypeScript, Zod, plugin-client и Faker → очищенный codegen/
    → parity и project helpers: facets, Query, cache tags, mock routes
    → Oxfmt только для codegen/
    → корневой TypeScript check
```

Отдельные `bundle`, `generate:client`, `generate:helpers` и `format:generated` нужны для диагностики; изменения проверяйте полным `gen`.

`gen:check` сохраняет SHA-256 всех файлов `codegen/`, запускает полный `gen` и обнаруживает изменённые, новые, удалённые и скрытые файлы:

```bash
npm --workspace @repo/api run gen:check
```

После изменения контракта сначала выполните генерацию и включите backend-артефакт и SDK в один diff.

## Petstore — отдельная fixture

Каталог `packages/api/openapi/` и generated `packages/api/petstore-codegen/` сохраняют покрытие Query, enum, mutations, ошибок, Faker и bodyless responses. Petstore не входит в продуктовый контракт или public facets `@repo/api`; тесты импортируют fixture прямым относительным путём.

Обновление fixture:

```bash
npm --workspace @repo/api run gen:petstore
```

Next.js не обслуживает `/pets`.

## Совместимость OpenAPI 3.2

Версии Kubb и его плагинов зафиксированы в `packages/api/package.json`. Встроенный валидатор адаптера объявляет поддержку только 2.0/3.0/3.1, поэтому `adapterOas.validate` выключен. Обязательные проверки — Redocly, сравнение Kubb AST с каноническим bundle и assertions generated types/runtime.

Проверки выполняются по `backend/openapi/eventhub.yaml`: `lint:openapi` и `gen:check`
работают с реальными операциями; HTTP-тесты backend проверяют их JSON-ответы
через PHPUnit и Opis. Из корня подготовленного проекта запускайте `make api-check`.
Команда также запускает runtime-тесты пакета `@repo/api` после проверки генерации.
Версия bundle остаётся 3.2.0. Совместимость новых конструкций проверяется при
реализации использующих их операций; отдельной EventHub compatibility fixture
и команды тестовой генерации нет.

Для bodyless responses project helper заменяет synthetic `unknown` Kubb на `undefined` в types и Zod. `date-time` генерируется как ISO-строка с обязательным offset/UTC.

Zod printer в `kubb.config.ts` сохраняет обязательность свойств с `default`:
для required-полей не генерируется `.default()`. Отсутствующие `schemaVersion`
в ответе 200 и `error` в legacy 404 дают `ZodError`, а не подставленное значение.
Метаданные исходного контракта, TypeScript и Faker при этом сохраняются;
defaults необязательных полей работают по-прежнему.

## Файлы

| Путь                                                           | Коммитить | Менять вручную       | Назначение                                         |
| -------------------------------------------------------------- | --------- | -------------------- | -------------------------------------------------- |
| `../../backend/openapi/eventhub.yaml`                          | Да        | Через backend export | Единственный продуктовый контракт                  |
| `redocly.yaml`, `kubb.config.ts`, `generators/`                | Да        | Да                   | Продуктовый pipeline                               |
| `openapi/`, `redocly.petstore.yaml`, `kubb.petstore.config.ts` | Да        | Да                   | Изолированная fixture                              |
| `codegen/`                                                     | Да        | Нет                  | Generated EventHub SDK                             |
| `petstore-codegen/`                                            | Да        | Нет                  | Generated fixture для тестов                       |
| `bundled.yaml`, `var/`                                         | Нет       | Нет                  | Временные bundle продуктового контракта и Petstore |

Kubb использует `output.clean: true`: генерация удалит ручные и устаревшие файлы. Меняйте источник, конфиг или постгенератор и повторяйте команду.

## Public facets

```ts
import type { EventResponse } from '@repo/api'

import { getEvent } from '@repo/api'
import { events } from '@repo/api/cache-tags' // только server
import { client, createClient } from '@repo/api/client'
import { fakeEventResponse } from '@repo/api/mocks'
import { getEventOptions } from '@repo/api/query'
import { zEventResponse } from '@repo/api/schemas'
```

Доступны ровно шесть точек входа: `@repo/api`, `/client`, `/query`, `/schemas`, `/mocks` и `/cache-tags`. Внутренние пути `codegen/` не являются API приложения.

## SDK options и результат

```ts
const result = await getEvent({ path: { sourceId: 'event_123' } })

if (result.error !== undefined) {
    // Включая legacy { error: 'event_not_found' } для HTTP 404.
    return
}

result.data.event.title
result.response
```

HTTP-ошибка по умолчанию возвращает `{ data: undefined, error, response }`; `throwOnError: true` включает исключения. JSON успеха и документированные JSON-ошибки проходят сгенерированные Zod-схемы. Native `Response`, Fetch/Next.js options, CSV bytes и пустой 204 сохраняются транспортом.

```ts
await getEvent({
    cache: 'force-cache',
    next: { revalidate: 60, tags: ['Events', 'Events:sourceId:event_123'] },
    path: { sourceId: 'event_123' },
})
```

## TanStack Query

Генератор создаёт factories, а не готовые hooks:

```tsx
'use client'

import { getEventOptions } from '@repo/api/query'
import { useQuery } from '@tanstack/react-query'

const event = useQuery(getEventOptions({ path: { sourceId } }))
```

В ключ попадают нормализованные публичные заголовки `Accept`, `Accept-Language` и `Content-Type`. Для непубличных заголовков задавайте несекретный `cacheScope`, чтобы не смешивать кеш пользователей. Токен в `cacheScope` не помещайте. Petstore-fixture отдельно покрывает mutations и offset-based Infinite Query.

## Добавление реализованной операции

1. Реализуйте Symfony endpoint и точные DTO; укажите стабильный `operationId`, параметры, auth, Content-Type и все применимые ответы.
2. Добавьте реальные `WebTestCase`-проверки успеха и отказов через общий OpenAPI response validator.
3. Выполните `make api-gen` и включите обновлённые schema/SDK одной ревизией.
4. Проверьте backend PHPUnit, тесты `@repo/api`, `gen:check` и корневой `tsc`.
5. Проверьте публичные экспорты, Query keys, mocks и cache tags. Не добавляйте плановые операции как заглушки.

Приватные SDK-операции сайта подключаются внутри server-only checkout-адаптера: он преобразует HttpOnly-cookie в Bearer. Bearer не передаётся браузерному JavaScript.

## Связанные документы

- [Правило завершения HTTP API и статусы политик](../../docs/api-contract-delivery.md)
- [Backend OpenAPI и provider-тесты](../../backend/README.md#openapi)
- [Как API-запрос доходит до backend](bff-proxy.md)
- [Режим моков](mock-mode.md)
- [Кеширование и теги](cache-and-streaming.md)
- [Тестирование проекта](testing-guidelines.md)
