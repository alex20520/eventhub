<?php

declare(strict_types=1);

namespace App\Event\Documentation;

use App\Event\DTO\Output\EventNotFoundOutputDTO;
use App\Event\DTO\Output\EventResponseOutputDTO;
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
            description: 'Локаль отображаемого текста задаётся сегментом пути; неподдерживаемая или отсутствующая локаль не маршрутизируется и возвращает 404.',
            tags: ['Events'],
            security: [],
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
                    description: 'Опубликованное событие',
                    content: new OA\JsonContent(ref: new Model(type: EventResponseOutputDTO::class, name: 'EventResponse')),
                ),
                new OA\Response(
                    response: 404,
                    description: 'Событие не найдено или снято с публикации',
                    content: new OA\JsonContent(ref: new Model(type: EventNotFoundOutputDTO::class, name: 'LegacyEventNotFound')),
                ),
            ],
        );
    }
}
