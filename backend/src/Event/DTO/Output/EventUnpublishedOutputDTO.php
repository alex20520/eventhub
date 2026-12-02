<?php

declare(strict_types=1);

namespace App\Event\DTO\Output;

use OpenApi\Attributes as OA;

#[OA\Schema(required: ['schemaVersion', 'status'], additionalProperties: false)]
final readonly class EventUnpublishedOutputDTO
{
    public function __construct(
        #[OA\Property(enum: [1])]
        public int $schemaVersion = 1,
        #[OA\Property(enum: ['unpublished'])]
        public string $status = 'unpublished',
    ) {
    }
}
