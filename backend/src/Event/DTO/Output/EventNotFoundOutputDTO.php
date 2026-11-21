<?php

declare(strict_types=1);

namespace App\Event\DTO\Output;

use OpenApi\Attributes as OA;

#[OA\Schema(required: ['error'])]
final readonly class EventNotFoundOutputDTO
{
    public function __construct(
        public string $error = 'event_not_found',
    ) {
    }
}
