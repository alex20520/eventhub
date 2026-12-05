<?php

declare(strict_types=1);

namespace App\Management\Documentation;

use App\Management\DTO\Output\EmployeeOccupancySummaryOutputDTO;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;

#[\Attribute(\Attribute::TARGET_METHOD)]
final class GetEmployeeOccupancySummaryDocumentation extends OA\Get
{
    public function __construct()
    {
        $headers = [new OA\Header(header: 'Cache-Control', schema: new OA\Schema(type: 'string', enum: ['no-store, private']))];
        parent::__construct(
            path: '/api/v1/events/{sourceId}/occupancy-summary',
            operationId: 'getEmployeeOccupancySummary',
            summary: 'Получить предварительную сводку занятости для сотрудника',
            description: 'Требует включённого серверного флага, ROLE_EMPLOYEE и ROLE_ADMIN либо ROLE_ORGANIZER с актуальным назначением. Вместимость и счётчики читаются одним SQL-снимком на calculatedAt. Истёкшие брони исключаются без worker при holdExpiresAt <= calculatedAt. Ответ содержит только числовую сводку без персональных данных. Все ответы имеют Cache-Control: private, no-store.',
            tags: ['Management'],
            security: [['bearerAuth' => []]],
            parameters: [new OA\PathParameter(name: 'sourceId', required: true, schema: new OA\Schema(type: 'string'))],
            responses: [
                new OA\Response(response: 200, description: 'Числовая сводка', headers: $headers,
                    content: new OA\JsonContent(ref: new Model(type: EmployeeOccupancySummaryOutputDTO::class, name: 'EmployeeOccupancySummary'))),
                new OA\Response(response: 401, description: 'unauthorized: нет действующей Bearer-сессии', headers: $headers,
                    content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
                new OA\Response(response: 403, description: 'feature_access_denied: нет роли сотрудника либо права на событие', headers: $headers,
                    content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
                new OA\Response(response: 404, description: 'feature_not_available: флаг выключен; event_not_found: допущенный пользователь запросил неизвестное событие', headers: $headers,
                    content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')),
            ],
        );
    }
}
