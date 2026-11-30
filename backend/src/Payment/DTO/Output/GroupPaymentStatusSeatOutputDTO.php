<?php

declare(strict_types=1);

namespace App\Payment\DTO\Output;

use App\Payment\Money;
use OpenApi\Attributes as OA;

/**
 * One seat of the current group composition in the payment-status read.
 *
 * Two independent facts are returned on purpose:
 * - `status` is the stored seat state;
 * - `effectiveStatus` applies the read instant, so a `pending_payment` seat
 *   whose original hold deadline has passed reads as `expired` even while the
 *   background expiry worker has not run. The stored row stays untouched.
 *
 * `amountMinor` is the saved price snapshot of the seat, never the current
 * Bitrix price.
 */
#[OA\Schema(required: ['registrationId', 'status', 'effectiveStatus', 'amountMinor', 'currency'])]
final readonly class GroupPaymentStatusSeatOutputDTO
{
    public function __construct(
        #[OA\Property(format: 'uuid')]
        public string $registrationId,
        #[OA\Property(
            description: 'Сохранённое состояние места.',
            enum: ['pending_payment', 'confirmed', 'expired', 'cancelled'],
        )]
        public string $status,
        #[OA\Property(
            description: 'Состояние места на момент чтения: `pending_payment` с истёкшим исходным сроком читается как `expired` без изменения сохранённой строки.',
            enum: ['pending_payment', 'confirmed', 'expired', 'cancelled'],
        )]
        public string $effectiveStatus,
        #[OA\Property(
            description: 'Сохранённая стоимость места в копейках: число до 9007199254740991 включительно, выше точная десятичная строка. Не текущая цена Битрикса.',
            oneOf: [
                new OA\Schema(type: 'integer', minimum: 0, maximum: 9007199254740991),
                new OA\Schema(type: 'string', pattern: '^[0-9]+$', maxLength: 19),
            ],
        )]
        public int|string $amountMinor,
        #[OA\Property(description: 'Буквенный код валюты сохранённой цены места; null для бесплатного места.')]
        public ?string $currency,
    ) {
    }

    /** @param array<string, mixed> $row */
    public static function fromRow(array $row): self
    {
        return new self(
            registrationId: (string) $row['registration_id'],
            status: (string) $row['seat_status'],
            effectiveStatus: (string) $row['effective_status'],
            amountMinor: Money::wireNumeric((string) $row['seat_amount_minor']),
            currency: null === $row['seat_currency'] ? null : (string) $row['seat_currency'],
        );
    }
}
