<?php

declare(strict_types=1);

namespace App\Identity\Documentation;

use OpenApi\Attributes as OA;

#[\Attribute(\Attribute::TARGET_METHOD)]
final class CreateSessionDocumentation extends OA\Post
{
    public function __construct()
    {
        parent::__construct(
            path: '/api/v1/auth/sessions',
            operationId: 'createSession',
            summary: 'Подтвердить код и создать сессию',
            tags: ['Identity'],
            security: [],
            requestBody: new OA\RequestBody(
                required: true,
                content: new OA\JsonContent(
                    required: ['email', 'code'],
                    properties: [
                        new OA\Property(property: 'email', type: 'string', format: 'email', maxLength: 254),
                        new OA\Property(property: 'code', type: 'string', pattern: '^[0-9]{6}$', minLength: 6, maxLength: 6),
                    ],
                    type: 'object',
                    additionalProperties: false,
                ),
            ),
            responses: [
                new OA\Response(
                    response: 201,
                    description: 'Сессия создана',
                    headers: [
                        new OA\Header(
                            header: 'Cache-Control',
                            description: 'Запрет кэширования ответа с токеном',
                            schema: new OA\Schema(type: 'string', enum: ['no-store']),
                        ),
                    ],
                    content: new OA\JsonContent(
                        required: ['token', 'expiresAt'],
                        properties: [
                            new OA\Property(property: 'token', type: 'string', minLength: 1),
                            new OA\Property(property: 'expiresAt', type: 'string', format: 'date-time'),
                        ],
                        type: 'object',
                        additionalProperties: false,
                    ),
                ),
                new OA\Response(
                    response: 401,
                    description: 'Код недействителен',
                    content: new OA\JsonContent(ref: '#/components/schemas/IdentityError'),
                ),
                new OA\Response(
                    response: 422,
                    description: 'Некорректные email или код',
                    content: new OA\JsonContent(ref: '#/components/schemas/IdentityError'),
                ),
            ],
        );
    }
}
