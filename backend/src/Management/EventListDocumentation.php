<?php

declare(strict_types=1);

namespace App\Management;

use OpenApi\Attributes as OA;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

#[Exclude]
#[\Attribute(\Attribute::TARGET_METHOD)]
final class EventListDocumentation extends OA\Get
{
    public function __construct(string $scope, bool $participants = false)
    {
        $integer = new OA\Schema(type: 'integer', minimum: 1, maximum: 2147483647);
        parent::__construct(
            path: "/api/v1/$scope/events".($participants ? '/{sourceId}/participants' : ''), operationId: 'list'.ucfirst($scope).($participants ? 'Participants' : 'Events'),
            summary: $participants ? 'Получить рабочий список участников' : 'Получить рабочий список событий', security: [['bearerAuth' => []]], tags: ['Management'],
            parameters: [
                ...($participants ? [
                    new OA\Parameter(name: 'sourceId', in: 'path', required: true, schema: new OA\Schema(type: 'string')),
                    new OA\Parameter(name: 'status', in: 'query', schema: new OA\Schema(type: 'string', default: 'confirmed')),
                ] : []),
                new OA\Parameter(name: 'page', in: 'query', schema: $integer),
                new OA\Parameter(name: 'page_size', in: 'query', schema: clone $integer),
                new OA\Parameter(name: 'locale', in: 'query', schema: new OA\Schema(type: 'string', enum: ['ru', 'en'])),
            ],
            responses: [
                new OA\Response(response: 200, description: 'Рабочий список', content: new OA\JsonContent(ref: '#/components/schemas/'.($participants ? 'ManagementParticipants' : 'ManagementEvents'))),
                ...array_map(static fn (int $status) => new OA\Response(response: $status, description: 'Ошибка запроса', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')), $participants ? [401, 403, 404, 422] : [401, 403, 422]),
            ],
        );
    }
}
