<?php

declare(strict_types=1);

namespace App\Registration\DTO\Output;

use App\Payment\Money;
use App\Payment\PaymentContinuationAvailability;
use OpenApi\Attributes as OA;

#[OA\Schema(required: ['allowed', 'reason', 'groupId', 'paymentVersion', 'amountMinor', 'currency', 'holdExpiresAt', 'paymentStatusUrl'])]
final readonly class RegistrationPayActionOutputDTO
{
    public function __construct(
        public bool $allowed,
        #[OA\Property(enum: ['free', 'hold_expired', 'no_pending_seats', 'payment_already_accounted', 'awaiting_reconciliation', null], nullable: true)]
        public ?string $reason,
        #[OA\Property(format: 'uuid')]
        public string $groupId,
        #[OA\Property(minimum: 1, description: 'Текущая версия состава для POST /api/v1/registration-groups/{groupId}/payments. Команда повторно проверяет доступность оплаты.')]
        public int $paymentVersion,
        #[OA\Property(description: 'Сумма оставшихся мест по сохранённым ценам, без отменённых и истёкших мест.', oneOf: [new OA\Schema(type: 'integer', minimum: 0, maximum: 9007199254740991), new OA\Schema(type: 'string', pattern: '^[0-9]{1,19}$', maxLength: 19)])]
        public int|string $amountMinor,
        public ?string $currency,
        #[OA\Property(format: 'date-time', description: 'Первоначальный срок группы; чтение его не продлевает.')]
        public ?string $holdExpiresAt,
        #[OA\Property(format: 'uri-reference', description: 'GET состояния той же группы. Ссылка шлюза выдаётся только в offer этого платёжного API; GET кабинета не создаёт попытку.')]
        public string $paymentStatusUrl,
    ) {
    }

    public static function fromSnapshot(?string $snapshot): ?self
    {
        if (null === $snapshot) {
            return null;
        }
        $row = json_decode($snapshot, true, 512, JSON_THROW_ON_ERROR);
        $reason = PaymentContinuationAvailability::reason($row);

        return new self(
            allowed: null === $reason,
            reason: $reason,
            groupId: (string) $row['group_id'],
            paymentVersion: (int) $row['payment_version'],
            amountMinor: Money::wireNumeric((string) $row['amount_minor']),
            currency: $row['currency'],
            holdExpiresAt: null === $row['hold_expires_at'] ? null : (new \DateTimeImmutable($row['hold_expires_at']))->format(\DateTimeInterface::RFC3339),
            paymentStatusUrl: '/api/v1/registration-groups/'.$row['group_id'].'/payment-status',
        );
    }
}
