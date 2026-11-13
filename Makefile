.PHONY: up down logs ps smoke reset calm chaos-default

# Порты берём из .env (как docker compose); если .env нет, он создаётся из .env.example по правилу ниже.
-include .env
GATEWAY_PORT ?= 8081
PARTNER_PORT ?= 8082
MAILPIT_UI_PORT ?= 8025
TOXIPROXY_API_PORT ?= 8474

GATEWAY ?= http://localhost:$(GATEWAY_PORT)
PARTNER ?= http://localhost:$(PARTNER_PORT)
MAILPIT ?= http://localhost:$(MAILPIT_UI_PORT)
TOXIPROXY ?= http://localhost:$(TOXIPROXY_API_PORT)

.env:
	cp .env.example .env

## Поднять все двойники
up: .env
	docker compose up -d --build

## Остановить
down:
	docker compose down

logs:
	docker compose logs -f --tail=100

ps:
	docker compose ps

## Быстрая проверка, что всё живое
smoke: .env
	./scripts/smoke.sh

## Очистить платежи, билеты и письма
reset:
	curl -fsS -X POST $(GATEWAY)/_admin/reset && echo
	curl -fsS -X POST $(PARTNER)/_admin/reset && echo
	curl -fsS -X DELETE $(MAILPIT)/api/v1/messages >/dev/null && echo "mailpit: очищено"

## Выключить все сбои до перезапуска (для локальной отладки)
calm:
	curl -fsS -X PUT $(GATEWAY)/_admin/chaos -H 'Content-Type: application/json' \
	  -d '{"error_rate":0,"timeout_rate":0,"webhook_late_rate":0,"webhook_duplicate_rate":0}' && echo
	curl -fsS -X PUT $(PARTNER)/_admin/chaos -H 'Content-Type: application/json' \
	  -d '{"slow_rate":0,"error_rate":0,"timeout_rate":0,"duplicate_rate":0}' && echo
	docker compose stop mail-chaos
	-curl -fsS -X DELETE $(TOXIPROXY)/proxies/smtp/toxics/slow
	curl -fsS -X POST $(TOXIPROXY)/proxies/smtp -H 'Content-Type: application/json' -d '{"enabled":true}' && echo

## Вернуть сбои из .env
chaos-default:
	curl -fsS -X POST $(GATEWAY)/_admin/chaos/reset && echo
	curl -fsS -X POST $(PARTNER)/_admin/chaos/reset && echo
	docker compose up -d mail-chaos
