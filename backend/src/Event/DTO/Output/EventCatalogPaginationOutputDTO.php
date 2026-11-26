<?php

declare(strict_types=1);

namespace App\Event\DTO\Output;

use OpenApi\Attributes as OA;

#[OA\Schema(required: ['page', 'pageSize', 'totalItems'])]
final readonly class EventCatalogPaginationOutputDTO
{
    public function __construct(
        #[OA\Property(minimum: 1, maximum: 2147483647)]
        public int $page,
        #[OA\Property(minimum: 0)]
        public int $totalItems,
        #[OA\Property(minimum: 1, maximum: 2147483647)]
        public int $pageSize,
    ) {
    }
}
