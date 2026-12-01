<?php

declare(strict_types=1);

namespace App\Registration\DTO\Output;

use App\Payment\Money;
use App\Payment\RefundReason;
use App\Payment\RefundStatus;
use OpenApi\Attributes as OA;

#[OA\Schema(required: ['refundId', 'paymentId', 'status', 'reason', 'amountMinor', 'currency'])]
final readonly class CancellationRefundOutputDTO
{
    public function __construct(
        #[OA\Property(format: 'uuid')]
        public string $refundId,
        #[OA\Property(format: 'uuid')]
        public string $paymentId,
        #[OA\Property(enum: [RefundStatus::Reserved->value, RefundStatus::Uncertain->value, RefundStatus::Succeeded->value, RefundStatus::Failed->value])]
        public string $status,
        #[OA\Property(enum: [RefundReason::CancelledShare->value, RefundReason::LateCaptureUnrestored->value, RefundReason::CaptureAfterStart->value, RefundReason::ExcessPayment->value])]
        public string $reason,
        #[OA\Property(oneOf: [
            new OA\Schema(type: 'integer', minimum: 0, maximum: 9007199254740991),
            new OA\Schema(type: 'string', pattern: '^[0-9]+$', maxLength: 19),
        ])]
        public int|string $amountMinor,
        public string $currency,
    ) {
    }

    /** @param array<string, mixed> $row */
    public static function fromRow(array $row): self
    {
        return new self(
            (string) $row['refund_id'], (string) $row['payment_id'],
            RefundStatus::from((string) $row['status'])->value,
            RefundReason::from((string) $row['reason'])->value,
            Money::wireNumeric((string) $row['amount_minor']), (string) $row['currency'],
        );
    }
}
