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
            description: 'Отменяет подтверждённое место, включая бесплатное, или действующую неоплаченную бронь. Отменить место может его участник по подтверждённому email сессии (в том числе при `participantId=null`), автор создавшей его группы или администратор; роль организатора и назначение организатором права не дают, и такое чужое место неотличимо от неизвестного — HTTP 404 `registration_not_found`. Административная роль даёт только доступ к месту: активность, истечение, включительная граница 15 минут и сохраняемый снимок у всех допущенных вызывающих одинаковые. Тела запроса у команды нет: исполнитель берётся из сессии, момент отмены — из серверных часов после блокировки мероприятия, финансовые значения клиент не задаёт; любое непустое тело даёт HTTP 422 `invalid_cancellation_request` без побочных эффектов. Место, снимок отмены и одна запись истории сохраняются одной транзакцией, после чего место и активный email доступны новой записи, а сохранённые цены, остальные места и первоначальный срок брони не меняются. Новая отмена принимается включительно за 15 минут до начала мероприятия; после границы — HTTP 409 `cancellation_closed`. Истёкшая бронь не освобождается повторно: HTTP 409 `registration_not_cancellable` с `details.reason=expired`. Повтор уже отменённого места возвращает принятые идентификатор и время, не создавая новую историю, снимок или возврат. Неизвестный, чужой и синтаксически неверный идентификатор возвращают одинаковый HTTP 404 `registration_not_found`. Финансовая проекция и возврат относятся к отдельным задачам этого change: команда не создаёт финансовую операцию и не объявляет оплату или возврат.',
            tags: ['Registrations'],
            security: [['bearerAuth' => []]],
            parameters: [
                new OA\PathParameter(
                    name: 'registrationId',
                    description: 'Идентификатор места. Неверная форма идентификатора не раскрывает причину и даёт тот же 404.',
                    required: true,
                    schema: new OA\Schema(type: 'string'),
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
                    description: 'Отмена невозможна: `cancellation_closed` после крайнего срока либо `registration_not_cancellable` с `details.reason` (`expired` — истёкшая бронь, `cancelled` — отменённое место без сохранённого снимка)',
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
                    description: 'Непустое тело запроса: `invalid_cancellation_request`',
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
