# Tasks

**Definition of Done:** целевые `php bin/phpunit --filter …` из `backend/` с тестовым PostgreSQL и `make api-check` из корня; при изменении контракта также `make api-gen` из корня и `npm --workspace @repo/api run test` из `frontend/`.

## 1. Каталог

Контракт: [Search and filter published events](specs/event-catalog-api/spec.md#requirement-search-and-filter-published-events).

- [x] 1.1 Добавить `GET /api/v1/{locale}/events` (`listEvents`) с обязательной локалью `ru|en` в пути, выборкой опубликованных событий и пагинацией. `EventCatalogListApiTest`: порядок при равных датах, границы `page` и клиентского `page_size`, размер по умолчанию `20`, применённый `pageSize`, пустая страница и точный `totalItems`.
- [x] 1.2 Настроить публичный доступ к списку и запрет HTTP-кэширования. `EventCatalogListApiTest`: гостевой GET/HEAD и запросы с Bearer, в том числе неверным.
- [x] 1.3 Добавить цену к элементам списка. `EventCatalogListApiTest`: бесплатное и платное событие, границы точного представления.
- [x] 1.4 Добавить актуальный остаток к элементам списка. `EventCatalogListApiTest`: сравнить остаток и причину с деталями до и после истечения резерва без воркера; `calculatedAt` независимых ответов не сравнивать.
- [x] 1.5 Фильтровать по `city` и `topic`. `EventCatalogFacetFilterApiTest`: каждый фильтр отдельно и пересечение, неизвестные и пустые коды, невалидная форма, исключение снятого события.
- [x] 1.6 Фильтровать по `date_from` и `date_to`. `EventCatalogDateFilterApiTest`: локальный день одного UTC-момента в разных зонах, включительные и односторонние границы, диапазон лет, високосные и невалидные даты.

## 2. Локализация и детали

Контракт: [Localized details and live availability](specs/event-catalog-api/spec.md#requirement-localized-details-and-live-availability).

- [x] 2.1 Локализовать название и описание списка и деталей по обязательному сегменту `/{locale}`. `EventCatalogLocaleApiTest`: `ru`/`en`, частичный перевод, пустое и отсутствующее поле, невалидная или отсутствующая локаль пути даёт router `404`, query `locale` не переопределяет путь; в `EventApiTest` проверить совместимость полей и документированные ответы деталей `200/404` без 422 за локаль.
- [x] 2.2 Добавить локализованную программу. `EventProgrammeApiTest`: перевод, русский fallback, пустое и отсутствующее значение.
- [x] 2.3 Добавить локализованные биографии. `EventSpeakerBioApiTest`: перевод и fallback по каждому спикеру, пустая и отсутствующая биография, прежние поля и порядок.
- [x] 2.4 Добавить цену в детали. `EventPriceApiTest`: бесплатное и платное событие, границы точного представления, одинаковая цена в списке и деталях.
- [x] 2.5 Добавить момент открытия регистрации. `EventRegistrationOpensAtApiTest`: точное значение со смещением и отсутствие настройки; регрессия `EventAvailabilityApiTest`.
- [x] 2.6 Запретить HTTP-кэширование деталей до включения необязательной аутентификации. `EventDetailsCacheApiTest`: успешные ответы и неизвестный ID; невалидная локаль пути проверяется в `EventCatalogLocaleApiTest`.

## 3. Поиск и свободные места

Контракт: [Search and filter published events](specs/event-catalog-api/spec.md#requirement-search-and-filter-published-events).

- [x] 3.1 Добавить поиск `query`. `EventCatalogSearchApiTest`: точные ID на фиксированном CMS-наборе, регистр кириллицы и латиницы, пробелы и многословный запрос, совпадение в описании, fallback и скрытый перевод, буквальные спецсимволы, пустой результат, невалидная форма и обновление проекции.
- [x] 3.2 Добавить фильтр `available_only`. `EventCatalogAvailableOnlyApiTest`: полное событие и конфликт, граница истечения резерва, свободные места при недоступной записи, допустимые и невалидные значения. Для всех фильтров вместе проверить точные ID, `totalItems` и вторую страницу после фильтрации.
- [x] 3.3 Проверить планы запросов списка и поиска на репрезентативной выборке; добавить миграцию только для недостающих индексов.

## 4. Снятое событие

Контракт: [Unpublished event access](specs/event-catalog-api/spec.md#requirement-unpublished-event-access). Выкладка: [Migration Plan](design.md#migration-plan).

- [x] 4.1 Включить необязательный Bearer для деталей и применить приватную политику кэша. `EventDetailsAuthenticationApiTest`, `EventDetailsCacheApiTest`: гость, действующая сессия, неверный, истёкший и отозванный токены, штатный `401`, кэш и неизменный доступ к списку. Документация деталей: `200/401/404`; 422 за локаль не применяется, потому что локаль приходит обязательным сегментом пути.
- [x] 4.2 Возвращать нейтральное состояние для известного снятого события. `EventUnpublishedAccessApiTest`: точное нейтральное тело, приватный заголовок кэша, снятого нет в списке даже с Bearer; обновить прежние ожидания для снятого в `EventApiTest` и `EventAvailabilityApiTest`, сохранить legacy `404` для неизвестного ID.
- [x] 4.3 Возвращать полные снятые детали по [условиям допуска](specs/event-catalog-api/spec.md#scenario-access-depends-on-an-eligible-seat). `EventUnpublishedAccessApiTest`: один URL для гостя, постороннего, участника и коллеги без `participant_id`, границы права, закрытая запись и приватный заголовок кэша. Проверить OpenAPI и SDK: две непересекающиеся формы `200`, сохранение `status`, сужение по `event`, отклонение ответа без `schemaVersion` или с legacy `error`.

Проверка 4.1 (2026-12-02): целевой PHPUnit-набор `EventDetails(Authentication|Cache)ApiTest|EventCatalogListApiTest|EventApiTest|EventCatalogLocaleApiTest` — 68 тестов, 1284 проверки; `make api-gen` и `make api-check` успешны (PHPUnit: 922 теста, 23951 проверка, один предусмотренный skip изолированного acceptance; SDK: 279 тестов). Прямой HTTP-запрос к Symfony подтверждает `401`, Bearer challenge и нормализованный заголовок `Cache-Control: no-store, private`; OpenAPI и SDK описывают это значение.

Проверка 4.2 (2026-12-02): целевой PHPUnit-набор `EventUnpublishedAccessApiTest|EventDetails(Authentication|Cache)ApiTest|EventApiTest|EventAvailabilityApiTest|EventCatalogListApiTest` — 74 теста, 2136 проверок на Symfony и PostgreSQL. Прямые HTTP GET/HEAD к Symfony подтвердили нейтральный `200`, `Cache-Control: no-store, private` и legacy `404` неизвестного ID. Экспорт OpenAPI `--check`, lint OpenAPI, генерация SDK `gen:check` и TypeScript успешны; затронутые unit-тесты SDK — 103 теста, браузерный `api-client.component.test.tsx` — 2 теста. Полные наборы и `make api-check` не запускались; полные снятые детали остаются задачей 4.3.

Проверка 4.3 (2026-12-03): целевой PHPUnit-набор `EventUnpublishedAccessApiTest|EventApiTest|EventDetailsAuthenticationApiTest|EventDetailsCacheApiTest|EventAvailabilityApiTest` — 95 тестов, 2360 проверок на PostgreSQL; пакет API/SDK — 293 теста. `make api-gen`, экспорт OpenAPI `--check`, lint OpenAPI (9 предупреждений существующих участков), `doctrine:schema:validate`, `gen:check`, TypeScript и `git diff --check` успешны. Вместо полного `make api-check` выполнены его проверки контракта и генерации с указанным целевым backend-набором по ограничению задачи. Живой HTTP-путь Symfony → SDK → кабинет → страница проверен для 8 ролей: 3 полных и 5 нейтральных ответов; временные проверочные сессии удалены, отчёт без токенов — `var/acceptance/event-catalog-43-real-path.json`. Инструкция браузерной приёмки и повторяемые тестовые данные: backend/EVENT-UNPUBLISHED-ACCESS.md.
