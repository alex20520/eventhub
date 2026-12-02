<?php

declare(strict_types=1);

namespace App\Event\Documentation;

use App\Event\DTO\Output\EventNotFoundOutputDTO;
use App\Event\DTO\Output\EventResponseOutputDTO;
use App\Event\DTO\Output\EventUnpublishedOutputDTO;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;

#[\Attribute(\Attribute::TARGET_METHOD)]
final class GetEventDocumentation extends OA\Get
{
    public function __construct()
    {
        parent::__construct(
            path: '/api/v1/{locale}/events/{sourceId}',
            operationId: 'getEvent',
            summary: 'Получить событие по стабильному идентификатору источника',
            description: 'Доступен гостю и с необязательной Bearer-сессией. Предъявленный неверный, истёкший или отозванный токен возвращает 401 до поиска события. Все ответы деталей запрещают кэширование: Cache-Control: private, no-store. Локаль отображаемого текста задаётся сегментом пути; неподдерживаемая или отсутствующая локаль не маршрутизируется и возвращает 404, а не 422.',
            tags: ['Events'],
            security: [[], ['bearerAuth' => []]],
            parameters: [
                new OA\PathParameter(
                    name: 'locale',
                    description: 'Локаль отображаемого текста. Допустимы только `ru` и `en`.',
                    required: true,
                    schema: new OA\Schema(type: 'string', enum: ['ru', 'en']),
                ),
                new OA\PathParameter(
                    name: 'sourceId',
                    description: 'Идентификатор события в источнике контента',
                    required: true,
                    schema: new OA\Schema(type: 'string'),
                ),
            ],
            responses: [
                new OA\Response(
                    response: 200,
                    description: 'Полные детали опубликованного события; для снятого — полные детали со status=unpublished при собственном confirmed или действующем pending_payment месте, иначе только нейтральное состояние. Принадлежность определяется по participant_id или подтверждённому email сессии, авторство заявки и служебная роль права не дают.',
                    headers: $this->cacheHeaders(),
                    content: new OA\JsonContent(oneOf: [
                        new OA\Schema(ref: new Model(type: EventResponseOutputDTO::class, name: 'EventResponse')),
                        new OA\Schema(ref: new Model(type: EventUnpublishedOutputDTO::class, name: 'EventUnpublished')),
                    ]),
                ),
                new OA\Response(
                    response: 401,
                    description: 'Предъявлена недействительная Bearer-сессия: `unauthorized`',
                    headers: [
                        ...$this->cacheHeaders(),
                        new OA\Header(
                            header: 'WWW-Authenticate',
                            schema: new OA\Schema(type: 'string', enum: ['Bearer']),
                        ),
                    ],
                    content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse'),
                ),
                new OA\Response(
                    response: 404,
                    description: 'Неизвестный идентификатор события',
                    headers: $this->cacheHeaders(),
                    content: new OA\JsonContent(ref: new Model(type: EventNotFoundOutputDTO::class, name: 'LegacyEventNotFound')),
                ),
            ],
        );
    }

    /** @return list<OA\Header> */
    private function cacheHeaders(): array
    {
        return [new OA\Header(
            header: 'Cache-Control',
            description: 'Приватный ответ без хранения в HTTP-кэше',
            schema: new OA\Schema(type: 'string', enum: ['no-store, private']),
        )];
    }
}
