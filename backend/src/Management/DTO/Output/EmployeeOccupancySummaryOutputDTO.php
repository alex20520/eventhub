<?php

declare(strict_types=1);

namespace App\Management\DTO\Output;

use OpenApi\Attributes as OA;

#[OA\Schema(required: ['eventId', 'capacity', 'confirmedSeats', 'heldSeats', 'occupiedSeats', 'availableSeats', 'capacityConflict', 'calculatedAt'], additionalProperties: false)]
final readonly class EmployeeOccupancySummaryOutputDTO
{
    public function __construct(
        public string $eventId,
        #[OA\Property(minimum: 0)]
        public int $capacity,
        #[OA\Property(minimum: 0)]
        public int $confirmedSeats,
        #[OA\Property(description: 'Только pending_payment с holdExpiresAt > calculatedAt.', minimum: 0)]
        public int $heldSeats,
        #[OA\Property(description: 'confirmedSeats + heldSeats; при конфликте не обрезается до capacity.', minimum: 0)]
        public int $occupiedSeats,
        #[OA\Property(description: 'При конфликте вместимости всегда 0.', minimum: 0)]
        public int $availableSeats,
        #[OA\Property(description: 'Сохранённый конфликт импорта либо occupiedSeats > capacity.')]
        public bool $capacityConflict,
        #[OA\Property(type: 'string', format: 'date-time', description: 'Единый серверный момент SQL-снимка, с микросекундами.')]
        public string $calculatedAt,
    ) {
    }
}
