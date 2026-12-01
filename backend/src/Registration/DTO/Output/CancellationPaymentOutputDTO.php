<?php

declare(strict_types=1);

namespace App\Registration\DTO\Output;

use App\Payment\Money;
use App\Payment\PaymentStatus;
use OpenApi\Attributes as OA;

#[OA\Schema(required: ['paymentId', 'status', 'amountMinor', 'currency', 'capturedAt'])]
final readonly class CancellationPaymentOutputDTO
{
    public function __construct(
        #[OA\Property(format: 'uuid')]
        public string $paymentId,
        #[OA\Property(enum: [PaymentStatus::Created->value, PaymentStatus::Uncertain->value, PaymentStatus::Pending->value, PaymentStatus::Succeeded->value, PaymentStatus::Failed->value, PaymentStatus::Expired->value])]
        public string $status,
        #[OA\Property(description: 'Доля только этого места из снимка попытки, без общей суммы группы.', oneOf: [
            new OA\Schema(type: 'integer', minimum: 0, maximum: 9007199254740991),
            new OA\Schema(type: 'string', pattern: '^[0-9]+$', maxLength: 19),
        ])]
        public int|string $amountMinor,
        public string $currency,
        #[OA\Property(format: 'date-time', description: 'Известный точный момент списания; null, пока факт не установлен.')]
        public ?string $capturedAt,
    ) {
    }

    /** @param array<string, mixed> $row */
    public static function fromRow(array $row): self
    {
        return new self(
            (string) $row['payment_id'], PaymentStatus::from($row['status'])->value,
            Money::wireNumeric($row['amount_minor']), $row['currency'],
            null === $row['captured_at'] ? null : (new \DateTimeImmutable($row['captured_at']))->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.uP'),
        );
    }
}
