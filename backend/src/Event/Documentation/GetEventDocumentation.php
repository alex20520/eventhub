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
            path: '/api/v1/events/{sourceId}',
            operationId: 'getEvent',
            summary: 'Получить событие по стабильному идентификатору источника',
            tags: ['Events'],
            security: [],
            parameters: [
                new OA\PathParameter(
                    name: 'sourceId',
                    description: 'Идентификатор события в источнике контента',
                    schema: new OA\Schema(type: 'string'),
                ),
                new OA\QueryParameter(name: 'locale', description: 'Локаль отображаемого текста.', schema: new OA\Schema(type: 'string', enum: ['ru', 'en'], default: 'ru')),
            ],
            responses: [
                new OA\Response(
                    response: 200,
                    description: 'Опубликованное событие',
                    content: new OA\JsonContent(ref: new Model(type: EventResponseOutputDTO::class, name: 'EventResponse')),
                ),
                new OA\Response(
                    response: 404,
                    description: 'Событие не найдено',
                    content: new OA\JsonContent(ref: new Model(type: EventNotFoundOutputDTO::class, name: 'LegacyEventNotFound')),
                ),
                new OA\Response(
                    response: 422,
                    description: 'Некорректная локаль: `invalid_event_query`',
                    content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse'),
                ),
            ],
        );
    }
}
