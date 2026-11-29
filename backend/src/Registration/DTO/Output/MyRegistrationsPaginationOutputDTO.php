<?php

declare(strict_types=1);

namespace App\Registration\DTO\Output;

use OpenApi\Attributes as OA;

#[OA\Schema(required: ['page', 'pageSize', 'totalItems'])]
final readonly class MyRegistrationsPaginationOutputDTO
{
    public function __construct(
        #[OA\Property(minimum: 1, maximum: 2147483647)]
        public int $page,
        #[OA\Property(minimum: 1, maximum: 2147483647)]
        public int $pageSize,
        #[OA\Property(minimum: 0, description: 'Число доступных мест после проверки прав и фильтра периода, до пагинации.')]
        public int $totalItems,
    ) {
    }
}
