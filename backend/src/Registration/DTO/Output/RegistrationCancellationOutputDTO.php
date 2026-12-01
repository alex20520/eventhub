<?php

declare(strict_types=1);

namespace App\Registration\DTO\Output;

use App\Registration\CancellationResult;
use App\Registration\CancellationRefundWindow;
use OpenApi\Attributes as OA;

/** Неизменяемые факты принятой отмены, общие для всех допущенных вызывающих. */
#[OA\Schema(required: ['cancellationId', 'registrationId', 'groupId', 'status', 'cancelledAt', 'actorId', 'startsAtAtCancellation', 'refundWindow'])]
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
        #[OA\Property(format: 'uuid')]
        public string $actorId,
        #[OA\Property(format: 'date-time')]
        public string $startsAtAtCancellation,
        #[OA\Property(
            description: 'Сохранённое положение отмены относительно границы 24 часов; само по себе не обещает возврат без фактов списания Payment.',
            enum: [CancellationRefundWindow::AtOrBefore24Hours->value, CancellationRefundWindow::LessThan24Hours->value],
        )]
        public string $refundWindow,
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
            actorId: $result->actorId,
            startsAtAtCancellation: $result->startsAtAtCancellation->format(\DateTimeInterface::RFC3339),
            refundWindow: $result->refundWindow->value,
        );
    }
}
