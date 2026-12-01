<?php

declare(strict_types=1);

namespace App\Registration\Documentation;

use App\Registration\DTO\Output\CancelRegistrationResponseOutputDTO;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;

#[\Attribute(\Attribute::TARGET_METHOD)]
final class CancelRegistrationDocumentation extends OA\Post
{
    public function __construct()
    {
        parent::__construct(
            path: '/api/v1/registrations/{registrationId}/cancellation',
            operationId: 'cancelRegistration',
            summary: 'Отменить одно место',
            description: 'Отменяет подтверждённое место, включая бесплатное, или действующую неоплаченную бронь. Отменить место может его участник по подтверждённому email сессии (в том числе при `participantId=null`), автор создавшей его группы или администратор; роль организатора и назначение организатором права не дают, и такое чужое место неотличимо от неизвестного — HTTP 404 `registration_not_found`. Административная роль даёт только доступ к месту: активность, истечение, включительная граница 15 минут и сохраняемый снимок у всех допущенных вызывающих одинаковые. Тела запроса у команды нет: исполнитель берётся из сессии, момент отмены — из серверных часов после блокировки мероприятия, финансовые значения клиент не задаёт; любое непустое тело даёт HTTP 422 `invalid_cancellation_request` без побочных эффектов. Место, снимок отмены и одна запись истории сохраняются одной транзакцией, после чего место и активный email доступны новой записи, а сохранённые цены, остальные места и первоначальный срок брони не меняются. Новая отмена принимается включительно за 15 минут до начала мероприятия; после границы — HTTP 409 `cancellation_closed`. Истёкшая бронь не освобождается повторно: HTTP 409 `registration_not_cancellable` с `details.reason=expired`. Повтор уже отменённого места возвращает принятые идентификатор и время, не создавая новую историю, снимок или возврат. Неизвестный, чужой и синтаксически неверный идентификатор возвращают одинаковый HTTP 404 `registration_not_found`. Неизменяемый снимок cancellation содержит исходные actorId, cancelledAt, startsAtAtCancellation и refundWindow. Отдельный список refunds каждый раз читает текущие операции Payment только для доли этого места, включая полный возврат платежа в пределах этой доли; поздний успех возврата меняет финансовую часть ответа. Пустой список не доказывает отсутствие списания или отказ в возврате. Объект financial показывает актуальное состояние: awaiting_reconciliation, not_required с причиной free_seat/unpaid, no_refund с причиной less_than_24_hours, refund_pending, refunded или refund_failed. payments=[] означает отсутствие попытки, status=uncertain — неизвестный исход существующей операции. refunds=[] не означает отказа в праве на возврат. Причина в остальных состояниях null. Снимок отмены остаётся исходным после переносов и финансовых обновлений. Новая отмена сохраняет положенное финансовое намерение в своей транзакции; повтор и чтение не создают новую операцию и не вызывают шлюз.',
            tags: ['Registrations'],
            security: [['bearerAuth' => []]],
            parameters: [
                new OA\PathParameter(
                    name: 'registrationId',
                    description: 'Идентификатор места. Неверная форма идентификатора не раскрывает причину и даёт тот же 404.',
                    required: true,
                    schema: new OA\Schema(type: 'string'),
                ),
                new OA\HeaderParameter(
                    name: 'Idempotency-Key',
                    description: 'Необязательный ключ пользователя и операции отмены. Пустое или пробельное значение считается отсутствующим. Тот же ключ для другого доступного места даёт 409 idempotency_key_conflict; ключ создания записи независим. Повтор проверяет действующие права и возвращает исходный снимок даже после cutoff; financial и refunds читаются заново.',
                    required: false,
                    schema: new OA\Schema(type: 'string', maxLength: 200),
                ),
            ],
            responses: [
                new OA\Response(
                    response: 200,
                    description: 'Отмена принята либо повторена: сохранённое решение с неизменяемыми идентификатором и временем отмены',
                    headers: [
                        new OA\Header(
                            header: 'Cache-Control',
                            description: 'Запрет кэширования персонального ответа',
                            schema: new OA\Schema(type: 'string', enum: ['no-store']),
                        ),
                    ],
                    content: new OA\JsonContent(ref: new Model(type: CancelRegistrationResponseOutputDTO::class, name: 'CancelRegistrationResponse')),
                ),
                new OA\Response(
                    response: 401,
                    description: 'Требуется действующая Bearer-сессия: `unauthorized`',
                    headers: [
                        new OA\Header(
                            header: 'Cache-Control',
                            description: 'Запрет кэширования персонального ответа',
                            schema: new OA\Schema(type: 'string', enum: ['no-store']),
                        ),
                    ],
                    content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse'),
                ),
                new OA\Response(
                    response: 404,
                    description: 'Место не найдено или не разрешено этому пользователю: `registration_not_found`',
                    headers: [
                        new OA\Header(
                            header: 'Cache-Control',
                            description: 'Запрет кэширования персонального ответа',
                            schema: new OA\Schema(type: 'string', enum: ['no-store']),
                        ),
                    ],
                    content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse'),
                ),
                new OA\Response(
                    response: 409,
                    description: 'Конфликт ключа для другого места: `idempotency_key_conflict`. Отмена невозможна: `cancellation_closed` после крайнего срока либо `registration_not_cancellable` с `details.reason` (`expired` — истёкшая бронь, `cancelled` — отменённое место без сохранённого снимка)',
                    headers: [
                        new OA\Header(
                            header: 'Cache-Control',
                            description: 'Запрет кэширования персонального ответа',
                            schema: new OA\Schema(type: 'string', enum: ['no-store']),
                        ),
                    ],
                    content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse'),
                ),
                new OA\Response(
                    response: 422,
                    description: 'Непустое тело запроса или Idempotency-Key длиннее 200 символов: `invalid_cancellation_request`',
                    headers: [
                        new OA\Header(
                            header: 'Cache-Control',
                            description: 'Запрет кэширования персонального ответа',
                            schema: new OA\Schema(type: 'string', enum: ['no-store']),
                        ),
                    ],
                    content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse'),
                ),
            ],
        );
    }
}
