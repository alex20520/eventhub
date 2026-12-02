# Проверить доступ к снятому событию через кабинет

Сценарий для координатора проверяет реальный Symfony → generated SDK → Next.js
путь пункта 4.3 `add-event-catalog-api`. Нужен запущенный обычный Compose-стенд
с миграциями, frontend на `http://localhost:3000`, прокси на
`http://localhost:8090` и Mailpit на `http://localhost:8025`.

1. Из корня репозитория подготовьте только выделенные данные сценария:

   ```sh
   docker compose -f docker-compose.yml -f docker-compose.app.yml exec -T postgres psql -v ON_ERROR_STOP=1 -U eventhub -d eventhub < backend/tests/Fixtures/unpublished-event-access.sql
   ```

   Повторный запуск восстанавливает статусы тестовых мест и даёт резерву ещё
   час; чужие события и записи не меняются. Токены и сессии SQL не создаёт.

2. Откройте `http://localhost:3000/ru/auth?returnTo=%2Fru%2Fcabinet`.
   Войдите по email `unpublished-attendee@example.test`, используя код из
   Mailpit. В кабинете откройте «Участник 4.3» либо перейдите на
   `/ru/cabinet/registrations/43e00000-0000-4000-8000-000000000101`.
   Нажмите ссылку открытия мероприятия: маршрут должен стать
   `/ru/events/acceptance-unpublished-43`. Ожидаются название
   «4.3: снятое мероприятие», текст «Закрытые детали для участника и коллеги»
   и отметка снятия. Запись недоступна, страница имеет `noindex`.

3. В отдельном браузерном профиле войдите как
   `unpublished-colleague@example.test`. Откройте место
   `/ru/cabinet/registrations/43e00000-0000-4000-8000-000000000102` и ту же
   ссылку мероприятия. Результат должен совпасть с участником; в БД у этого
   места `participant_id IS NULL`, право даёт подтверждённый email сессии.
   Для `unpublished-pending@example.test` место заканчивается на `000104`;
   до срока резерва оно также даёт полные детали.

4. Войдите как `unpublished-representative@example.test` и откройте
   `/ru/cabinet/registration-groups/43e00000-0000-4000-8000-000000000100`.
   Откройте в составе заявки детали места коллеги `000102`, затем ссылку
   мероприятия. Заявка и чужое место доступны автору, но мероприятие даёт нейтральное
   состояние снятия без закрытого текста. Тот же результат ожидается у
   `unpublished-cancelled@example.test` (место `000105`) и
   `unpublished-expired@example.test` (место `000106`), у гостя и у
   `unpublished-outsider@example.test` со служебными ролями.
   Гость и посторонний открывают URL события напрямую.

5. Для проверки потери права без обработчика истечения, после проверки
   действующего резерва выполните:

   ```sh
   docker compose -f docker-compose.yml -f docker-compose.app.yml exec -T postgres psql -v ON_ERROR_STOP=1 -U eventhub -d eventhub -c "UPDATE registration SET hold_expires_at = date_trunc('second', clock_timestamp()) WHERE id = '43e00000-0000-4000-8000-000000000104'"
   ```

   Обновите URL мероприятия в профиле `unpublished-pending@example.test`:
   детали должны сразу исчезнуть. Вызов `getEvent` не меняет статус места;
   фоновый обработчик может независимо перевести его в `expired`.
   Повтор шага 1 восстанавливает данные для новой проверки.

6. Повторите путь с `/en/` вместо `/ru/`: разрешённому пользователю доступны
   те же детали с русским fallback. Без сессии запрос
   `GET http://localhost:8000/api/v1/ru/events/acceptance-unpublished-43`
   возвращает ровно `{"schemaVersion":1,"status":"unpublished"}`.
   Снимите локально факт `200` и `Cache-Control: no-store, private`,
   отсутствие события в каталоге и legacy `404` для неизвестного ID.
   В отчёт достаточно включить маршрут, email, результат и снимок страницы;
   значения кодов входа, cookie и Authorization не сохраняйте.

Целевые автоматические проверки из корня:

```sh
docker compose -f docker-compose.yml -f docker-compose.app.yml exec -T -e APP_DEBUG=1 api php bin/phpunit --filter 'EventUnpublishedAccessApiTest|EventApiTest|EventDetailsAuthenticationApiTest|EventDetailsCacheApiTest|EventAvailabilityApiTest'
docker compose -f docker-compose.yml -f docker-compose.app.yml exec -T frontend npm --workspace @repo/api run test
```

`EventUnpublishedAccessApiTest` проверяет GET/HEAD в RU/EN, доступ по ID либо
email, отсутствие права автора и служебных ролей, чужое событие, отмену,
истечение без worker, другое подходящее место и точную границу резерва
за микросекунду до срока, в срок и после. SDK-проверки принимают обе
непересекающиеся формы `200`, сохраняют маркер снятия и отклоняют пропуск
`schemaVersion`, неверный `status` и legacy `error` в успешном ответе.

Проверка 2026-12-03: 95 целевых backend-тестов (2360 проверок), 293 теста
пакета API/SDK, экспорт и lint OpenAPI, `gen:check` и TypeScript прошли.
Живые HTTP-запросы к Symfony и Next.js проверены для восьми ролей: три
полных и пять нейтральных результатов; в HTML проверены `noindex`, отсутствие
токенов и закрытого текста у недопущенных пользователей. Для этой проверки
использовались временные сессии в БД, удалённые после запросов; вход по коду
и браузерный переход остаются шагами приёмки выше. Отчёт без секретов:
`var/acceptance/event-catalog-43-real-path.json`.
