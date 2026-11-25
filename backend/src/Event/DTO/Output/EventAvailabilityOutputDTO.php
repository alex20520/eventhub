<?php

declare(strict_types=1);

namespace App\Event\DTO\Output;

use App\Registration\Availability;
use OpenApi\Attributes as OA;

#[OA\Schema(required: ['availableSeats', 'canRegister', 'reason', 'calculatedAt'], additionalProperties: true)]
final readonly class EventAvailabilityOutputDTO
{
    public function __construct(
        #[OA\Property(minimum: 0)]
        public int $availableSeats,
        public bool $canRegister,
        #[OA\Property(enum: ['registration_not_open', 'registration_closed', 'capacity_conflict', 'no_seats', null])]
        public ?string $reason,
        #[OA\Property(format: 'date-time')]
        public string $calculatedAt,
    ) {
    }

    public static function fromAvailability(Availability $availability): self
    {
        return new self($availability->availableSeats, $availability->canRegister, $availability->reason, $availability->calculatedAt->format(\DateTimeInterface::RFC3339));
    }
}
