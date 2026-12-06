.DEFAULT_GOAL := help
.PHONY: help up down logs ps smoke reset calm chaos-default api-gen api-check

# Полный стенд: приложения EventHub, БД, прокси и двойники внешних сервисов.
APP_COMPOSE = docker compose -f docker-compose.yml -f docker-compose.app.yml
.PHONY: bootstrap app-up app-down app-logs app-ps app-smoke sync
.PHONY: frontend-deps backend-deps backend-migrate backend-migrations
.PHONY: bitrix-migrate bitrix-migrations bitrix-seed
.PHONY: bitrix-test proxy-test backend-test frontend-api-test
.PHONY: cache-clear backend-cache-clear bitrix-cache-clear

## Показать справку по командам (также выводится при запуске make без аргументов).
help:
	@awk '/^## / {description = substr($$0, 4); next} /^[[:alnum:]_.-]+:/ {if (description != "") {split($$0, parts, ":"); printf "  %-22s %s\n", parts[1], description} description = ""}' $(firstword $(MAKEFILE_LIST))

.PHONY: demo-seed demo-events
## Создать в Битриксе подборку из 22 мероприятий и импортировать её в Symfony.
demo-events:
	$(APP_COMPOSE) exec -T bitrix php /opt/eventhub/seed.php --catalog
	$(APP_COMPOSE) exec -T api php bin/console app:events:sync

## Наполнить локальный стенд после bootstrap ролями и данными для проверки нагрузки.
demo-seed:
	bash scripts/seed-demo.sh

## Проверить историю миграций и контент программы без БД; нужен образ после bootstrap.
bitrix-test:
	docker run --rm --entrypoint php -v "$(CURDIR)/bitrix:/project:ro" eventhub-bitrix-dev -d display_errors=1 /project/tests/migration-plan.php
	docker run --rm --entrypoint php -v "$(CURDIR)/bitrix:/project:ro" eventhub-bitrix-dev -d display_errors=1 /project/tests/programme-items.php
	docker run --rm --entrypoint php -v "$(CURDIR)/bitrix:/project:ro" eventhub-bitrix-dev -d display_errors=1 /project/tests/admin-form.php

## Экспортировать OpenAPI из Symfony и перегенерировать frontend SDK; нужны зависимости после bootstrap.
# HTTP-серверы, внешние сервисы, миграции и установка зависимостей не выполняются.
api-gen:
	$(APP_COMPOSE) run --rm --no-deps -e APP_DEBUG=1 api php bin/console app:openapi:export
	$(APP_COMPOSE) run --rm --no-deps -v "$(CURDIR)/backend:/backend:ro" frontend npm --workspace @repo/api run lint:openapi
	$(APP_COMPOSE) run --rm --no-deps -v "$(CURDIR)/backend:/backend:ro" frontend npm --workspace @repo/api run gen

## Проверить экспорт, OpenAPI, реальные HTTP-ответы и generated SDK после bootstrap.
api-check:
	$(APP_COMPOSE) run --rm --no-deps -e APP_DEBUG=1 api php bin/console app:openapi:export --check
	$(APP_COMPOSE) run --rm --no-deps -v "$(CURDIR)/backend:/backend:ro" frontend npm --workspace @repo/api run lint:openapi
	$(APP_COMPOSE) up -d postgres
	$(APP_COMPOSE) run --rm --no-deps api php bin/console doctrine:schema:validate
	$(APP_COMPOSE) run --rm --no-deps -e APP_DEBUG=1 api php bin/phpunit
	$(APP_COMPOSE) run --rm --no-deps -v "$(CURDIR)/backend:/backend:ro" frontend npm --workspace @repo/api run gen:check
	$(APP_COMPOSE) run --rm --no-deps frontend npm --workspace @repo/api run test

## Запустить все backend-тесты PHPUnit; нужны зависимости и миграции после bootstrap.
backend-test:
	$(APP_COMPOSE) up -d --wait postgres
	$(APP_COMPOSE) run --rm --no-deps -e APP_DEBUG=1 api php bin/phpunit

## Запустить frontend-тесты API/SDK; нужны зависимости после bootstrap.
frontend-api-test:
	$(APP_COMPOSE) run --rm --no-deps frontend npm --workspace @repo/api run test

## Проверить смену IP сервисов без перезапуска прокси; нужны Docker и Python 3.
proxy-test:
	python3 scripts/check-proxy-dns.py

## Очистить кеш Symfony и Битрикса на запущенном стенде.
cache-clear:
	$(MAKE) backend-cache-clear
	$(MAKE) bitrix-cache-clear

## Очистить кеш Symfony на запущенном стенде.
backend-cache-clear:
	$(APP_COMPOSE) exec -T api php bin/console cache:clear

## Очистить обычный и управляемый кеш Битрикса на запущенном стенде.
bitrix-cache-clear:
	$(APP_COMPOSE) exec -T bitrix php -r 'require "/opt/eventhub/bootstrap.php"; BXClearCache(true); \Bitrix\Main\Application::getInstance()->getManagedCache()->cleanAll(); echo "Bitrix cache cleared.\n";'

## Применить новые миграции Битрикса на запущенном стенде.
bitrix-migrate:
	$(APP_COMPOSE) exec -T bitrix php /opt/eventhub/migrate.php up

## Показать статус миграций Битрикса на запущенном стенде.
bitrix-migrations:
	$(APP_COMPOSE) exec -T bitrix php /opt/eventhub/migrate.php status

## Создать отсутствующее тестовое мероприятие, сохранив существующий контент.
bitrix-seed:
	$(APP_COMPOSE) exec -T bitrix php /opt/eventhub/seed.php

## Подготовить и запустить полный стенд: зависимости, CMS, миграции и импорт мероприятия.
# Использовать при первом запуске; повторный запуск сохраняет данные в томах.
bootstrap:
	bash scripts/bootstrap.sh

## Запустить подготовленный полный стенд и дождаться готовности, без установки зависимостей.
app-up: .env
	$(APP_COMPOSE) up -d --wait --wait-timeout 720
	@bash scripts/app-urls.sh

## Остановить полный стенд и удалить его контейнеры и сеть, сохранив тома с данными.
app-down:
	$(APP_COMPOSE) down

## Смотреть логи полного стенда; Ctrl+C завершает просмотр.
app-logs:
	$(APP_COMPOSE) logs -f --tail=100

## Показать состояние контейнеров полного стенда.
app-ps:
	$(APP_COMPOSE) ps -a

## Установить зависимости frontend по lock-файлу и перезапустить сервис после bootstrap.
frontend-deps:
	$(APP_COMPOSE) stop frontend
	$(APP_COMPOSE) run --rm --no-deps frontend npm ci
	$(APP_COMPOSE) up -d --wait --wait-timeout 720 frontend

## Установить зависимости backend по lock-файлу и перезапустить API после bootstrap.
backend-deps:
	$(APP_COMPOSE) stop api
	$(APP_COMPOSE) run --rm --no-deps api composer install --no-interaction
	$(APP_COMPOSE) up -d --no-deps api

## Применить новые миграции Symfony к PostgreSQL на запущенном стенде.
backend-migrate:
	$(APP_COMPOSE) exec -T api php bin/console doctrine:migrations:migrate --no-interaction

## Показать статус миграций Symfony на запущенном стенде.
backend-migrations:
	$(APP_COMPOSE) exec -T api php bin/console doctrine:migrations:status --no-interaction

## Проверить запущенные API, БД, страницу мероприятия, защиту Bitrix API и маршруты прокси.
app-smoke:
	bash scripts/smoke-app.sh

## Вручную импортировать актуальные мероприятия из Битрикса в Symfony на запущенном стенде.
sync:
	$(APP_COMPOSE) exec -T api php bin/console app:events:sync

# Порты берём из существующего .env; команды запуска создают его по правилу ниже.
ifneq ($(wildcard .env),)
include .env
endif
GATEWAY_PORT ?= 8081
PARTNER_PORT ?= 8082
MAILPIT_UI_PORT ?= 8025
TOXIPROXY_API_PORT ?= 8474

GATEWAY ?= http://localhost:$(GATEWAY_PORT)
PARTNER ?= http://localhost:$(PARTNER_PORT)
MAILPIT ?= http://localhost:$(MAILPIT_UI_PORT)
TOXIPROXY ?= http://localhost:$(TOXIPROXY_API_PORT)

## Создать корневой .env из шаблона, если файла ещё нет.
.env:
	cp .env.example .env

## Собрать и запустить двойники: платёжный шлюз, партнёра, почту и имитацию сбоев.
up: .env
	docker compose up -d --build

## Остановить и удалить контейнеры и сеть двойников, сохранив тома с данными.
down:
	docker compose down

## Смотреть последние 100 строк логов двойников и новые записи; Ctrl+C завершает просмотр.
logs:
	docker compose logs -f --tail=100

## Показать состояние контейнеров двойников.
ps:
	docker compose ps

## Проверить двойники: создать и оплатить тестовый платёж, выпустить билет, проверить почту.
smoke: .env
	./scripts/smoke.sh

## Удалить тестовые платежи, билеты и письма из двойников; данные EventHub не очищаются.
reset:
	curl -fsS -X POST $(GATEWAY)/_admin/reset && echo
	curl -fsS -X POST $(PARTNER)/_admin/reset && echo
	curl -fsS -X DELETE $(MAILPIT)/api/v1/messages >/dev/null && echo "mailpit: очищено"

## Отключить сбои шлюза и партнёра, остановить имитацию сбоев почты и включить SMTP.
# Для локальной отладки; вернуть настройки командой make chaos-default.
calm:
	curl -fsS -X PUT $(GATEWAY)/_admin/chaos -H 'Content-Type: application/json' \
	  -d '{"error_rate":0,"timeout_rate":0,"webhook_late_rate":0,"webhook_duplicate_rate":0}' && echo
	curl -fsS -X PUT $(PARTNER)/_admin/chaos -H 'Content-Type: application/json' \
	  -d '{"slow_rate":0,"error_rate":0,"timeout_rate":0,"duplicate_rate":0}' && echo
	docker compose stop mail-chaos
	-curl -fsS -X DELETE $(TOXIPROXY)/proxies/smtp/toxics/slow
	curl -fsS -X POST $(TOXIPROXY)/proxies/smtp -H 'Content-Type: application/json' -d '{"enabled":true}' && echo

## Вернуть настройки сбоев шлюза и партнёра из окружения контейнеров и запустить сбои почты.
# После изменения .env сначала пересоздать контейнеры командой make up.
chaos-default:
	curl -fsS -X POST $(GATEWAY)/_admin/chaos/reset && echo
	curl -fsS -X POST $(PARTNER)/_admin/chaos/reset && echo
	docker compose up -d mail-chaos

.PHONY: registration-acceptance partial-group-payment-acceptance participant-ingress-test

## Проверить вход, создание записи и доставку письма на изолированном стенде.
registration-acceptance:
	bash scripts/run-registration-acceptance.sh --isolated-docker

## Проверить частичную оплату групповой заявки через тестовый платёжный шлюз.
partial-group-payment-acceptance:
	bash scripts/run-partial-group-payment-acceptance.sh

## Проверить доступ участника и сотрудников через прокси и выгрузку участников в CSV.
participant-ingress-test:
	bash scripts/check-participant-ingress.sh --isolated-docker

.PHONY: load-registration load-event-page
export EVENT_ID

## Проверить конкурентную регистрацию: make load-registration EVENT_ID=8.
load-registration:
	python3 scripts/load-registration.py "$$EVENT_ID" $(LOAD_ARGS)

## Проверить страницу события под нагрузкой: make load-event-page EVENT_ID=8.
load-event-page:
	@case "$$EVENT_ID" in ''|*[!0-9]*) echo 'Укажите числовой EVENT_ID, например EVENT_ID=8.' >&2; exit 2;; esac; \
	proxy_addr=$$($(APP_COMPOSE) port proxy 80) && \
	docker run --rm -i --network host \
	  -e EVENT_URL="http://eventhub.127.0.0.1.nip.io:$${proxy_addr##*:}/ru/events/$$EVENT_ID" \
	  grafana/k6 run - < scripts/load-event-page.js
