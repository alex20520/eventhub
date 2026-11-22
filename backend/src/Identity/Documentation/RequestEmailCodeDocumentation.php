<?php

declare(strict_types=1);

namespace App\Identity\Documentation;

use OpenApi\Attributes as OA;

#[\Attribute(\Attribute::TARGET_METHOD)]
final class RequestEmailCodeDocumentation extends OA\Post
{
    public function __construct()
    {
        parent::__construct(
            path: '/api/v1/auth/email-codes',
            operationId: 'requestEmailCode',
            summary: 'Запросить одноразовый код подтверждения email',
            tags: ['Identity'],
            security: [],
            requestBody: new OA\RequestBody(
                required: true,
                content: new OA\JsonContent(
                    required: ['email'],
                    properties: [
                        new OA\Property(property: 'email', type: 'string', format: 'email', maxLength: 254),
                    ],
                    type: 'object',
                    additionalProperties: false,
                ),
            ),
            responses: [
                new OA\Response(response: 202, description: 'Код принят в обработку'),
                new OA\Response(
                    response: 422,
                    description: 'Некорректный email',
                    content: new OA\JsonContent(ref: '#/components/schemas/IdentityError'),
                ),
                new OA\Response(
                    response: 429,
                    description: 'Превышена частота запросов кода',
                    content: new OA\JsonContent(ref: '#/components/schemas/IdentityError'),
                ),
            ],
        );
    }
}
