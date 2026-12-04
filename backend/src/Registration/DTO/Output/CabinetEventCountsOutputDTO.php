<?php

declare(strict_types=1);

namespace App\Registration\DTO\Output;

use OpenApi\Attributes as OA;

#[OA\Schema(required: ['current', 'past', 'cancelled'])]
final readonly class CabinetEventCountsOutputDTO
{
    public function __construct(
        #[OA\Property(minimum: 0)] public int $current,
        #[OA\Property(minimum: 0)] public int $past,
        #[OA\Property(minimum: 0)] public int $cancelled,
    ) {
    }
}
