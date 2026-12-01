<?php

declare(strict_types=1);

namespace App\Registration\DTO\Output;

use App\Registration\CancellationResult;
use OpenApi\Attributes as OA;

/**
 * Принятое решение отмены. Финансовых полей нет: их проекция — отдельная задача
 * этого change и не может быть объявлена этим ответом.
 */
#[OA\Schema(required: ['cancellationId', 'registrationId', 'groupId', 'status', 'cancelledAt'])]
final readonly class RegistrationCancellationOutputDTO
{
    public function __construct(
        #[OA\Property(format: 'uuid')]
        public string $cancellationId,
        #[OA\Property(format: 'uuid')]
        public string $registrationId,
        #[OA\Property(format: 'uuid')]
        public string $groupId,
        #[OA\Property(enum: ['cancelled'])]
        public string $status,
        #[OA\Property(
            format: 'date-time',
            description: 'Точный момент отмены по часам БД с микросекундами, полученный после блокировки мероприятия.',
        )]
        public string $cancelledAt,
    ) {
    }

    public static function fromResult(CancellationResult $result): self
    {
        return new self(
            cancellationId: $result->cancellationId,
            registrationId: $result->registrationId,
            groupId: $result->groupId,
            status: 'cancelled',
            cancelledAt: $result->cancelledAt->format('Y-m-d\TH:i:s.uP'),
        );
    }
}
