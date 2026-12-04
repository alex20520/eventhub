<?php

declare(strict_types=1);

namespace App\Registration\DTO\Output;

use OpenApi\Attributes as OA;

#[OA\Schema(required: ['email', 'name'])]
final readonly class CabinetProfileOutputDTO
{
    public function __construct(
        #[OA\Property(format: 'email')] public string $email,
        public ?string $name,
    ) {
    }
}
