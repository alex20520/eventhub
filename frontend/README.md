# EventHub Frontend

Самостоятельный Git-репозиторий интерфейса EventHub на основе Next.js Starter.
Страница `/events/{sourceId}` получает контент через Symfony API; для локального запуска используйте `make bootstrap` в родительском инфраструктурном репозитории.
Зависимости обновлены до стабильных версий, доступных 13 ноября 2026 года. Далее — справочная документация исходной основы; демонстрационный контракт Petstore пока сохранён, страница события использует отдельную проверку ответа Zod.

Стартовый монорепозиторий на Next.js для production: общие компоненты, типизированный API-клиент,
наблюдаемость и браузерные тесты.

## Быстрый старт

Требования: Node.js 24.15.0 или новее в ветке 24.x и npm 11.x.

```bash
npm ci
test -e .env || cp .env.example .env
npx lefthook install
npm run dev
```

Для страниц и participant API требуется [доверенный Nginx ingress](docs/participant-ingress.md).
Полный локальный стенд запускается через `make bootstrap` из корня проекта.
`npm run dev` запускает внутренний Next.js; прямые страницы без ingress получают отказ.

Существующий `.env` не перезаписывается и не дополняется: сверьте его с `.env.example`.
Next.js проверяет переменные при загрузке конфига. Заменяя локальные заглушки, следуйте
[справочнику переменных окружения](docs/environment.md).

Все E2E запускаются командой `npm run test:e2e` и включены в `npm run verify`.
Проект `chromium` использует текущий backend, проект `catalog` (каталог и маршрутизация) — изолированные
контрактные ответы API (тестовый HTTP ingress на 3101, API-фикстуры на 4101).
Playwright запускает loopback HTTP-фикстуру ingress на Node.js перед каждым Next.js
и генерирует серверный секрет; контейнеры и сети Docker не создаются. Уже занятые порты
не переиспользуются; при работающем стенде задайте `FRONT_PORT=3301`.
Только каталог: `npm run test:e2e -- --project=catalog`.
Отдельный сценарий: `npm run test:e2e -- --project=catalog --grep 'программа мероприятия'`.
Dev-сборки E2E хранятся в `.next/e2e-catalog` и `.next/e2e-development`, отдельно от основного сервера;
путь задаётся переменной `NEXT_DIST_DIR`. Не запускайте `npm run build` одновременно
с E2E: production build очищает `.next`, включая каталог dev-сервера тестов.
Проверку контрактных фикстур дополняет интеграционная проверка при выпуске API.

## Возможности

### Язык интерфейса

URL с сегментом `/ru` или `/en` определяет язык страницы и `html lang` независимо от cookie.
Афиша находится только на `/ru` и `/en`. Адреса без локали — `/`, `/auth`,
`/cabinet`, `/events/{sourceId}` и путь записи — выбирают язык через 307 по `eventhub_locale`
(также читается прежняя cookie `eventhub:locale`), затем по `Accept-Language`, по умолчанию RU.
Переключатель сохраняет предпочтение в HttpOnly cookie и переносит текущий путь и параметры
подборки на локализованный URL. Общие подписи добавляются в обе ветки
`src/i18n/messages.ts`; серверный `getLocale()` читает `locale()` из `next/root-params`,
компонент получает словарь через `getMessages(await getLocale())`,
клиентский получает локаль или нужную часть словаря в props. Загрузка использует `:lang()`
документа. Перевод контента и русский fallback по отдельным полям разрешает Symfony по
параметру SDK `locale`; явно пустой перевод сохраняется.

- Next.js 16 App Router, React 19, TypeScript 7 и Tailwind CSS 4.
- Cache Components включены; React Compiler работает только в production-сборках.
- npm workspaces для `@repo/core` и `@repo/api`.
- UI-примитивы в стиле Base UI/shadcn, безопасный вывод HTML и типизированная композиция
  TanStack Form в `@repo/core`.
- Контракт OpenAPI 3.2, проверка Redocly и генерация Kubb 5: типы TypeScript, Fetch SDK,
  плоский SDK, схемы Zod, опции TanStack Query, фабрики Faker и теги кеша.
  Публичные точки входа: `@repo/api`, `/client`, `/query`, `/schemas`, `/mocks` и
  `/cache-tags`.
- Серверные моки работают без бэкенда на внутренних сгенерированных маршрутах;
  [в браузере при разработке мешает BFF-префикс](docs/mock-mode.md#известное-ограничение-browser-development).
- Sentry, OpenTelemetry, логи Adze и метрики Prometheus.
- Модульные и браузерные компонентные тесты Vitest, Playwright E2E и Storybook.
- Oxfmt, Oxlint, Knip, JSCPD, Lefthook и Commitizen.

Контракт Petstore в `packages/api/openapi/` демонстрирует кодогенерацию, без бэкенда и обработчиков
Next.js. Kubb использует TypeScript 7 проекта без compiler hook; ограничения поддержки
OpenAPI 3.2 и проверки совместимости описаны в [API codegen](docs/api-codegen.md).

## Формы

`@repo/core/form` экспортирует общую типизированную фабрику форм `useAppForm`. Она регистрирует
поля text, textarea, number, date, phone, checkbox, switch, select, radio-group и slider вместе с
`SubmitButton`.

Передавайте событие отправки нативной `<form>` экземпляру TanStack Form. Схемы Zod 4 поддерживают
Standard Schema и передаются напрямую, без адаптера:

```tsx
'use client'

import { useAppForm } from '@repo/core/form'
import { z } from 'zod'

const projectSchema = z.object({ name: z.string().min(3) })

export function ProjectForm() {
    const form = useAppForm({
        defaultValues: { name: '' },
        validators: { onChange: projectSchema },
        onSubmit: ({ value }) => {
            // Отправьте типизированное значение на границу приложения.
        },
    })

    return (
        <form
            onSubmit={(event) => {
                event.preventDefault()
                void form.handleSubmit()
            }}
        >
            <form.AppField name="name">
                {(field) => <field.TextField label="Название проекта" />}
            </form.AppField>
            <form.AppForm>
                <form.SubmitButton>Сохранить</form.SubmitButton>
            </form.AppForm>
        </form>
    )
}
```

TanStack Form Devtools подключаются только при разработке, не в production и тестах. Импорты и
работа с компонентами — в
[справочнике `@repo/core`](docs/core-ui.md).

## Проверка

```bash
npm run verify:fast # форматирование, lint и TypeScript
npm run test        # все Vitest projects
npm run test:e2e    # Playwright E2E с development server
npm run verify      # полный локальный набор проверок
```

`verify` запускает `verify:fast`, Knip, JSCPD, все проекты Vitest, затем Playwright E2E.
Перед коммитом Lefthook форматирует файлы в индексе Git и запускает `verify:fast`.

GitLab CI проверяет воспроизводимость API codegen, затем разделяет `verify:fast` и Vitest на этапы, не запускает standalone Playwright E2E и не
собирает Next.js для развёртывания. `.gitlab/deploy.yaml` закомментирован: публикации и
развёртывания нет. Будущей задаче нужна собственная сборка или готовый неизменяемый артефакт — см.
[правила тестирования](docs/testing-guidelines.md) и
[руководство по развёртыванию](docs/deployment.md).

## Служебные endpoints

- Health: `/api/health`
- Readiness: `/api/ready`
- Prometheus metrics: `/api/metrics`

Health и readiness сейчас всегда возвращают `200`; readiness не проверяет внешние зависимости.
Для локальной production-проверки выполните `npm run build`, затем `npm run prod`.

## Документация

Начните с [индекса документации](docs/README.md):

- [Архитектура](docs/architecture.md)
- [Переменные окружения](docs/environment.md)
- [Генерация API-клиента](docs/api-codegen.md)
- [BFF proxy](docs/bff-proxy.md)
- [Режим моков](docs/mock-mode.md)
- [Кеширование и потоковый рендеринг](docs/cache-and-streaming.md)
- [Компоненты `@repo/core`](docs/core-ui.md)
- [Правила тестирования](docs/testing-guidelines.md)
- [Развёртывание](docs/deployment.md)

В рабочих списках организатора и администратора параметр `page` задаёт страницу по 20 строк.
В списке участников `status` принимает `confirmed` (по умолчанию), набор из
`confirmed,pending_payment,expired,cancelled` или отдельное `all`. При смене фильтра
открывается первая страница. Ссылка в предупреждении о вместимости ведёт на серверный
`BITRIX_ADMIN_URL`. При пустой настройке остаётся инструкция.

В административной таблице идентификатор места открывает карточку.
Она сохраняет `listPage` и `status` для возврата к тому же списку.
