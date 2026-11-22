<?php

declare(strict_types=1);

namespace App\Identity\Documentation;

use OpenApi\Attributes as OA;

#[\Attribute(\Attribute::TARGET_METHOD)]
final class RevokeSessionDocumentation extends OA\Delete
{
    public function __construct()
    {
        parent::__construct(
            path: '/api/v1/auth/session',
            operationId: 'revokeSession',
            summary: 'Отозвать текущую сессию',
            tags: ['Identity'],
            security: [['bearerAuth' => []]],
            responses: [
                new OA\Response(response: 204, description: 'Сессия отозвана'),
                new OA\Response(
                    response: 401,
                    description: 'Сессия отсутствует, истекла или уже отозвана',
                    content: new OA\JsonContent(ref: '#/components/schemas/IdentityError'),
                ),
            ],
        );
    }
}
