# Proposal

## Why

Создание именных заявок и доступ к кабинету требуют подтверждённого email. Веб и будущий мобильный клиент должны использовать одну серверную идентичность.

## What Changes

- Добавить вход по одноразовому коду, отзывную сессию и серверное определение ролей.
- Добавить устойчивую фоновую доставку через `EmailDelivery` и SMTP-двойник. Код входа станет первым типом письма.
- Опубликовать контракт входа, проверки сессии и выхода для прямого клиента Symfony и серверного адаптера Next.js.

## Capabilities

### New Capabilities

- `participant-api-identity` — Подтверждение адреса и отзывная API-сессия.
- `reliable-email-delivery` — Устойчивая фоновая SMTP-доставка, повторы, восстановление и диагностика.

### Modified Capabilities

Нет.

## Impact

Symfony Security, `App\Identity`, `App\Notification`, PostgreSQL и запуск воркера. Следует [принятой схеме](../../../../backend/AUTHENTICATION.md). Настройка cookie и формы входят в [add-event-registration-checkout](../2026-12-04-add-event-registration-checkout/proposal.md).
