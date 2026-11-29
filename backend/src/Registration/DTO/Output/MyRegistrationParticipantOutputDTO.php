<?php

declare(strict_types=1);

namespace App\Registration\DTO\Output;

use OpenApi\Attributes as OA;

#[OA\Schema(required: ['name', 'email'])]
final readonly class MyRegistrationParticipantOutputDTO
{
    public function __construct(
        public string $name,
        #[OA\Property(format: 'email')]
        public string $email,
    ) {
    }
}
