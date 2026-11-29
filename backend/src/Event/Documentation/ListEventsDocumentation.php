<?php

declare(strict_types=1);

namespace App\Event\Documentation;

use App\Event\DTO\Input\EventCatalogInputDTO;
use App\Event\DTO\Output\EventCatalogResponseOutputDTO;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;

#[\Attribute(\Attribute::TARGET_METHOD)]
final class ListEventsDocumentation extends OA\Get
{
    public function __construct()
    {
        parent::__construct(
            path: '/api/v1/{locale}/events',
            operationId: 'listEvents',
            summary: 'Получить каталог опубликованных событий',
            description: 'События отсортированы по времени начала и идентификатору источника. Локаль отображаемого текста задаётся сегментом пути; неподдерживаемая или отсутствующая локаль не маршрутизируется и возвращает 404.',
            tags: ['Events'],
            security: [],
            parameters: [
                new OA\PathParameter(
                    name: 'locale',
                    description: 'Локаль отображаемого текста. Допустимы только `ru` и `en`.',
                    required: true,
                    schema: new OA\Schema(type: 'string', enum: ['ru', 'en']),
                ),
                new OA\QueryParameter(name: 'query', description: 'Буквальная подстрока в отображаемом названии или описании, без учёта регистра.', schema: new OA\Schema(type: 'string')),
                new OA\QueryParameter(name: 'available_only', description: 'Оставить события со свободными местами независимо от статуса записи.', schema: new OA\Schema(type: 'boolean', default: false)),
                new OA\QueryParameter(
                    name: 'page',
                    description: 'Номер страницы, заданный десятичными цифрами.',
                    schema: new OA\Schema(type: 'integer', minimum: 1, maximum: 2147483647, default: 1),
                ),
                new OA\QueryParameter(name: 'city', description: 'Код города.', schema: new OA\Schema(type: 'string')),
                new OA\QueryParameter(
                    name: 'page_size',
                    description: 'Размер страницы. При отсутствии используется 20.',
                    schema: new OA\Schema(type: 'integer', minimum: 1, maximum: 2147483647, default: EventCatalogInputDTO::DEFAULT_PAGE_SIZE),
                ),
                new OA\QueryParameter(name: 'topic', description: 'Код темы.', schema: new OA\Schema(type: 'string')),
                new OA\QueryParameter(name: 'date_from', description: 'Первый локальный день события включительно.', schema: new OA\Schema(type: 'string', format: 'date')),
                new OA\QueryParameter(name: 'date_to', description: 'Последний локальный день события включительно.', schema: new OA\Schema(type: 'string', format: 'date')),
            ],
            responses: [
                new OA\Response(
                    response: 200,
                    description: 'Страница каталога',
                    content: new OA\JsonContent(ref: new Model(type: EventCatalogResponseOutputDTO::class, name: 'EventCatalogResponse')),
                ),
                new OA\Response(
                    response: 422,
                    description: 'Некорректные параметры каталога: `invalid_event_query`',
                    content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse'),
                ),
            ],
        );
    }
}
