<?php

declare(strict_types=1);

namespace App\Management;

use OpenApi\Attributes as OA;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

#[Exclude]
#[\Attribute(\Attribute::TARGET_METHOD | \Attribute::IS_REPEATABLE)]
final class ParticipantExportDocumentation extends OA\Get
{
    public function __construct(string $scope)
    {
        parent::__construct(path: "/api/v1/$scope/events/{sourceId}/participants/export",
            operationId: 'export'.ucfirst($scope).'Participants', summary: 'Скачать участников события',
            security: [['bearerAuth' => []]], tags: ['Management'], parameters: [
                new OA\Parameter(name: 'sourceId', in: 'path', required: true, schema: new OA\Schema(type: 'string')),
                new OA\Parameter(name: 'status', in: 'query', schema: new OA\Schema(type: 'string', default: 'confirmed')),
            ], responses: [
                new OA\Response(response: 200, description: 'CSV участников', headers: [
                    new OA\Header(header: 'Content-Length', description: 'Размер подготовленного CSV в байтах', required: true, schema: new OA\Schema(type: 'integer', minimum: 1)),
                    new OA\Header(header: 'Content-Disposition', description: 'attachment с ASCII-именем файла', schema: new OA\Schema(type: 'string')),
                    new OA\Header(header: 'Cache-Control', description: 'private, no-store', schema: new OA\Schema(type: 'string')),
                ], content: new OA\MediaType(mediaType: 'text/csv', schema: new OA\Schema(type: 'string', format: 'binary'))),
                ...array_map(static fn (int $status) => new OA\Response(response: $status, description: 'Ошибка выгрузки', content: new OA\JsonContent(ref: '#/components/schemas/ErrorResponse')), [401,403,404,409,422,429,503]),
            ]);
    }
}
