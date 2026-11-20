# EventHub API

Symfony 8.1, PHP 8.5, PostgreSQL. Этот каталог — самостоятельный Git-репозиторий. Для локального запуска используется Compose из родительского инфраструктурного репозитория.

```bash
docker compose -f docker-compose.yml -f docker-compose.app.yml up -d postgres api
docker compose -f docker-compose.yml -f docker-compose.app.yml exec api composer install
docker compose -f docker-compose.yml -f docker-compose.app.yml exec api php bin/console doctrine:migrations:migrate --no-interaction
```

Команды выполняются из родительского каталога. Порт API — 8000 по умолчанию, меняется через API_PORT.

- `GET /health` — доступность приложения.
- `GET /ready` — проверка соединения с PostgreSQL; HTTP 503 при недоступной БД.

Схему PostgreSQL меняют миграции Doctrine в migrations/. Тестовые мероприятия сюда напрямую не добавляются: источник контента — Битрикс.

`php bin/console app:events:sync` получает контент из BITRIX_API_URL, проверяет контракт версии 1 и транзакционно обновляет event_content по sourceId. Интеграционный секрет — BITRIX_API_SECRET. Невалидный ответ или ошибка источника завершают команду с кодом 1, не меняя сохранённый контент. Повторный импорт не создаёт дубликаты.

`GET /api/v1/events/{sourceId}` возвращает schemaVersion=1 и event; неизвестный sourceId — HTTP 404. `php bin/phpunit` проверяет контракт и HTTP API. Запускайте после bootstrap: HTTP-тесты читают импортированное из Битрикса тестовое мероприятие с sourceId=1, не записывая контент напрямую в PostgreSQL.
