<?php

declare(strict_types=1);

namespace App\Registration\DTO\Output;

use App\Registration\SeatResult;
use OpenApi\Attributes as OA;

#[OA\Schema(required: ['registrationId', 'participantName', 'status', 'amountMinor'])]
final readonly class RegistrationSeatOutputDTO
{
    public function __construct(
        public string $registrationId,
        public string $participantName,
        #[OA\Property(enum: ['pending_payment', 'confirmed'])]
        public string $status,
        #[OA\Property(
            description: 'Стоимость места в копейках на момент принятия: число до 9007199254740991 включительно, выше точная десятичная строка.',
            oneOf: [
                new OA\Schema(type: 'integer', minimum: 0, maximum: 9007199254740991),
                new OA\Schema(type: 'string', pattern: '^[0-9]+$', maxLength: 19),
            ],
        )]
        public int|string $amountMinor,
        #[OA\Property(description: 'Буквенный код валюты; null для бесплатного места.')]
        public ?string $currency = null,
    ) {
    }

    public static function fromSeat(SeatResult $seat): self
    {
        return new self(
            registrationId: $seat->registrationId,
            participantName: $seat->participantName,
            status: $seat->status->value,
            amountMinor: $seat->amountMinor <= 9007199254740991 ? $seat->amountMinor : (string) $seat->amountMinor,
            currency: $seat->currency,
        );
    }
}
