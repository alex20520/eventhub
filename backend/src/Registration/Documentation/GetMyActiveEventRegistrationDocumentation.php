<?php

declare(strict_types=1);

namespace App\Registration\Documentation;

use App\Registration\DTO\Output\MyActiveEventRegistrationResponseOutputDTO;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;

#[\Attribute(\Attribute::TARGET_METHOD)]
final class GetMyActiveEventRegistrationDocumentation extends OA\Get
{
    public function __construct()
    {
        parent::__construct(
            path: '/api/v1/me/events/{eventId}/registration',
            operationId: 'getMyActiveEventRegistration',
            summary: 'Получить своё действующее место на мероприятии',
            description: 'Адресное приватное чтение только по eventId и подтверждённому нормализованному email текущей сессии. Авторство группы и роли не дают собственного места. Возвращает confirmed или pending_payment строго до holdExpiresAt; отменённые и истёкшие записи исключены, включая ещё не обработанные фоновым обработчиком. При повторной записи возвращается действующее место. Отсутствие своего места и неизвестное событие дают одинаковый 200 с registration=null. Имена, email, состав группы и платёжные данные не выдаются. Чтение не изменяет данные, локализация не требуется.',
            tags: ['Registrations'],
            security: [['bearerAuth' => []]],
            parameters: [new OA\PathParameter(name: 'eventId', required: true, schema: new OA\Schema(type: 'string'))],
            responses: [
                new OA\Response(
                    response: 200,
                    description: 'Собственное действующее место или null',
                    headers: [new OA\Header(header: 'Cache-Control', schema: new OA\Schema(type: 'string', enum: ['no-store']))],
                    content: new OA\JsonContent(ref: new Model(type: MyActiveEventRegistrationResponseOutputDTO::class, name: 'MyActiveEventRegistrationResponse')),
                ),
                new OA\Response(
                    response: 401,
                    description: 'Требуется действующая Bearer-сессия',
                    headers: [new OA\Header(header: 'Cache-Control', schema: new OA\Schema(type: 'string', enum: ['no-store']))],
                    content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse'),
                ),
            ],
        );
    }
}
