<?php

declare(strict_types=1);

namespace App\Identity\Documentation;

use OpenApi\Attributes as OA;

#[\Attribute(\Attribute::TARGET_METHOD)]
final class GetSessionDocumentation extends OA\Get
{
    public function __construct()
    {
        parent::__construct(
            path: '/api/v1/auth/session',
            operationId: 'getSession',
            summary: 'Получить текущую сессию и пользователя',
            tags: ['Identity'],
            security: [['bearerAuth' => []]],
            responses: [
                new OA\Response(
                    response: 200,
                    description: 'Действующая сессия',
                    headers: [
                        new OA\Header(
                            header: 'Cache-Control',
                            description: 'Запрет кэширования персонального ответа',
                            schema: new OA\Schema(type: 'string', enum: ['no-store']),
                        ),
                    ],
                    content: new OA\JsonContent(
                        required: ['user', 'expiresAt'],
                        properties: [
                            new OA\Property(
                                property: 'user',
                                required: ['id', 'email', 'roles'],
                                properties: [
                                    new OA\Property(property: 'id', type: 'string', format: 'uuid'),
                                    new OA\Property(property: 'email', type: 'string', format: 'email'),
                                    new OA\Property(
                                        property: 'roles',
                                        type: 'array',
                                        items: new OA\Items(type: 'string'),
                                        minItems: 1,
                                        uniqueItems: true,
                                    ),
                                ],
                                type: 'object',
                                additionalProperties: false,
                            ),
                            new OA\Property(property: 'expiresAt', type: 'string', format: 'date-time'),
                        ],
                        type: 'object',
                        additionalProperties: false,
                    ),
                ),
                new OA\Response(
                    response: 401,
                    description: 'Сессия отсутствует, истекла или отозвана',
                    content: new OA\JsonContent(ref: '#/components/schemas/IdentityError'),
                ),
            ],
        );
    }
}
