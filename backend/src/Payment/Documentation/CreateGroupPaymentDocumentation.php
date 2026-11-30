<?php

declare(strict_types=1);

namespace App\Payment\Documentation;

use App\Payment\DTO\Input\CreateGroupPaymentInputDTO;
use App\Payment\DTO\Output\GroupPaymentOutputDTO;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;

#[\Attribute(\Attribute::TARGET_METHOD)]
final class CreateGroupPaymentDocumentation extends OA\Post
{
    public function __construct()
    {
        parent::__construct(
            path: '/api/v1/registration-groups/{groupId}/payments',
            operationId: 'createGroupPayment',
            summary: 'Создать общую попытку оплаты заявки',
            description: 'Доступна только автору заявки по Bearer-сессии; роль администратора или организатора права оплаты не добавляет. Чужая, неизвестная и синтаксически неверная группа дают одинаковый 404. Сумма и валюта берутся из сохранённых цен текущих оплачиваемых мест, а не из текущей цены Битрикса; новый срок брони не создаётся. Попытка, точное тело POST и ключ шлюза сохраняются до внешнего вызова. Шлюз вызывается вне транзакции и вне блокировки мероприятия. Для одной актуальной версии состава предлагается не более одной попытки, в том числе при параллельных запросах с разными Idempotency-Key. Повтор с тем же Idempotency-Key относится к исходной попытке даже после отказа или смены состава и не начинает другую оплату; другое тело под тем же ключом даёт 409 idempotency_key_conflict. Неизвестный результат сохраняется как uncertain: повтор исходного запроса восстанавливает тот же внешний ID по сохранённым ключу и телу, а не создаёт второе списание. Успешный ответ не подтверждает места: подписанные уведомления применяются отдельной операцией. Все ответы и ошибки запрещают кеширование (Cache-Control: no-store).',
            tags: ['Payments'],
            security: [['bearerAuth' => []]],
            parameters: [
                new OA\Parameter(
                    name: 'groupId',
                    in: 'path',
                    required: true,
                    description: 'Идентификатор группы заявок. Чужой, неизвестный и некорректный ID неразличимы и дают 404.',
                    schema: new OA\Schema(type: 'string', format: 'uuid'),
                ),
                new OA\HeaderParameter(
                    name: 'Idempotency-Key',
                    required: false,
                    description: 'Ключ повтора в области автора и операции createGroupPayment. То же тело возвращает исходную попытку (200), другое тело — 409. Ключ клиента не заменяет сохранённый ключ шлюза.',
                    schema: new OA\Schema(type: 'string', maxLength: 200),
                ),
            ],
            requestBody: new OA\RequestBody(
                required: true,
                content: new OA\JsonContent(ref: new Model(type: CreateGroupPaymentInputDTO::class, name: 'GroupPaymentRequest')),
            ),
            responses: [
                new OA\Response(
                    response: 201,
                    description: 'Новая попытка сохранена и вызван шлюз. `redirectUrl` присутствует только для оплачиваемого предложения текущей версии с действующим исходным сроком; null означает, что платить по этой попытке нельзя. `status` — внешний факт, а не подтверждение мест.',
                    content: new OA\JsonContent(ref: new Model(type: GroupPaymentOutputDTO::class, name: 'GroupPaymentResponse')),
                ),
                new OA\Response(
                    response: 200,
                    description: 'Существующая попытка возвращена: повтор с тем же Idempotency-Key или уже предлагаемая попытка текущей версии. Состояние и `redirectUrl` актуальны на момент ответа; исходная операция не заменяется новой.',
                    content: new OA\JsonContent(ref: new Model(type: GroupPaymentOutputDTO::class, name: 'GroupPaymentResponse')),
                ),
                new OA\Response(
                    response: 202,
                    description: 'Попытка сохранена, но результат шлюза неизвестен (`status` = created или uncertain) или требует сверки: таймаут, 5xx, нечитаемый или противоречивый ответ, а также HTTP 4xx на создание или повтор, который не доказывает отсутствие более раннего платежа. `redirectUrl` = null; попытка, сохранённые ключ и тело остаются, повтор безопасен и не создаёт второе списание.',
                    content: new OA\JsonContent(ref: new Model(type: GroupPaymentOutputDTO::class, name: 'GroupPaymentResponse')),
                ),
                new OA\Response(
                    response: 401,
                    description: 'Требуется действующая Bearer-сессия: `unauthorized`',
                    content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse'),
                ),
                new OA\Response(
                    response: 404,
                    description: 'Группа недоступна автору, неизвестна или имеет некорректный ID: `registration_group_not_found`',
                    content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse'),
                ),
                new OA\Response(
                    response: 409,
                    description: 'Команда не создала попытку: `payment_version_conflict` с `details.requestedVersion` и `details.currentVersion`; `payment_not_available` с `details.reason` (`free`, `hold_expired`, `no_pending_seats`); `payment_already_accounted`; `idempotency_key_conflict` для другого тела под тем же ключом.',
                    content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse'),
                ),
                new OA\Response(
                    response: 422,
                    description: 'Некорректное тело или ключ: `invalid_payment_request`. Тело принимает только целочисленную `paymentVersion` ≥ 1 без лишних полей.',
                    content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse'),
                ),
            ],
        );
    }
}
