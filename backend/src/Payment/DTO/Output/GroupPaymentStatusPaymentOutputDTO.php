<?php

declare(strict_types=1);

namespace App\Payment\DTO\Output;

use App\Payment\Money;
use App\Payment\PaymentReviewStatus;
use OpenApi\Attributes as OA;

/**
 * The visible financial fact of one stored payment attempt, never a seat
 * confirmation.
 *
 * The read does not pick the group's single counted payment (task 3.2) and
 * changes nothing. It makes the most important stored fact visible: an attempt
 * already accounted for the group first, then a recorded or already received
 * success that still awaits application, then an unresolved `created` or
 * `uncertain` attempt, and only otherwise the offered attempt of the current
 * composition or the latest ordinary attempt. So a known payment of an older
 * attempt is not hidden by a newer pending attempt and vice versa.
 *
 * `status` reports only what is known about this attempt's gateway payment: an
 * attempt whose POST has not been answered yet (`created`, `uncertain`) is not
 * the same as an absent attempt, and neither is a success. `accountedAt` marks
 * the single success counted for the group; a success recorded without it is
 * still awaiting the signed application step (tasks 1.5/3.2), so seats may stay
 * `pending_payment` while this status is already `succeeded`.
 * `signedSuccessReceivedAt` reports a signed success already stored in the
 * notification inbox: the attempt is then known to be paid but the money and
 * seat transition has not been applied yet. Neither value is a completed
 * confirmation, attempt resolution or refund.
 */
#[OA\Schema(required: [
    'paymentId',
    'paymentVersion',
    'attemptNumber',
    'status',
    'amountMinor',
    'currency',
    'holdExpiresAt',
    'createdAt',
    'capturedAt',
    'accountedAt',
    'signedSuccessReceivedAt',
    'reviewStatus',
    'refundedAmountMinor',
    'pendingRefundAmountMinor',
])]
final readonly class GroupPaymentStatusPaymentOutputDTO
{
    public function __construct(
        #[OA\Property(format: 'uuid')]
        public string $paymentId,
        #[OA\Property(description: 'Версия состава, для которой сохранена эта попытка. Может отличаться от текущей версии группы.')]
        public int $paymentVersion,
        #[OA\Property(description: 'Порядковый номер попытки внутри группы, начиная с 1.')]
        public int $attemptNumber,
        #[OA\Property(
            description: 'Внешний факт попытки: `created` — ответа шлюза ещё нет (POST мог уйти), `uncertain` — результат неизвестен, `pending` — шлюз ждёт оплаты, `succeeded` — оплачено (места подтверждает отдельный шаг), `failed`/`expired` — окончательный отказ.',
            enum: ['created', 'uncertain', 'pending', 'succeeded', 'failed', 'expired'],
        )]
        public string $status,
        #[OA\Property(
            description: 'Сумма сохранённого снимка мест этой попытки в копейках: число до 9007199254740991 включительно, выше точная десятичная строка.',
            oneOf: [
                new OA\Schema(type: 'integer', minimum: 1, maximum: 9007199254740991),
                new OA\Schema(type: 'string', pattern: '^[0-9]+$', maxLength: 19),
            ],
        )]
        public int|string $amountMinor,
        #[OA\Property(description: 'Буквенный код валюты сохранённого снимка попытки.')]
        public string $currency,
        #[OA\Property(format: 'date-time', description: 'Исходный срок брони, сохранённый вместе с этой попыткой. Новый срок не создаётся.')]
        public string $holdExpiresAt,
        #[OA\Property(format: 'date-time')]
        public string $createdAt,
        #[OA\Property(format: 'date-time', description: 'Время фактического списания от шлюза, с сохранённой точностью до микросекунд; null, пока успеха нет.')]
        public ?string $capturedAt,
        #[OA\Property(format: 'date-time', description: 'Признак единственного учтённого успеха группы. Значение есть только у учтённой попытки; успех без него ждёт применения подписанного уведомления. Это не решение о единственном платеже группы (3.2).')]
        public ?string $accountedAt,
        #[OA\Property(format: 'date-time', description: 'Момент приёма подписанного уведомления об успехе в inbox. null — подписанный успех по этой попытке ещё не принят; значение не подтверждает места.')]
        public ?string $signedSuccessReceivedAt,
        #[OA\Property(
            description: 'Сохранённое состояние финансовой сверки попытки.',
            enum: ['not_required', 'open', 'refund_pending', 'resolved_refunded', 'resolved_by_decision'],
        )]
        public string $reviewStatus,
        #[OA\Property(
            description: 'Сумма подтверждённых возвратов этой попытки в копейках: число до 9007199254740991 включительно, выше точная десятичная строка. Сумма строк возвратов попытки, а не подбор по сумме, поэтому два равных возврата остаются двумя операциями; 0 — подтверждённых возвратов нет.',
            oneOf: [
                new OA\Schema(type: 'integer', minimum: 0, maximum: 9007199254740991),
                new OA\Schema(type: 'string', pattern: '^[0-9]+$', maxLength: 19),
            ],
        )]
        public int|string $refundedAmountMinor,
        #[OA\Property(
            description: 'Сумма назначенных и неопределённых возвратов этой попытки в копейках: деньги ещё не подтверждены шлюзом, поэтому в `refundedAmountMinor` не входят. 0 — таких возвратов нет.',
            oneOf: [
                new OA\Schema(type: 'integer', minimum: 0, maximum: 9007199254740991),
                new OA\Schema(type: 'string', pattern: '^[0-9]+$', maxLength: 19),
            ],
        )]
        public int|string $pendingRefundAmountMinor,
    ) {
    }

    /** @param array<string, mixed> $row one row of the status projection */
    public static function fromRow(array $row): self
    {
        return new self(
            paymentId: (string) $row['fact_payment_id'],
            paymentVersion: (int) $row['fact_payment_version'],
            attemptNumber: (int) $row['fact_attempt_number'],
            status: (string) $row['fact_status'],
            amountMinor: Money::wireNumeric((string) $row['fact_amount_minor']),
            currency: (string) $row['fact_currency'],
            holdExpiresAt: self::moment((string) $row['fact_hold_expires_at']),
            createdAt: self::moment((string) $row['fact_created_at']),
            capturedAt: self::microMoment($row['fact_captured_at']),
            accountedAt: self::secondMoment($row['fact_accounted_at']),
            signedSuccessReceivedAt: self::secondMoment($row['fact_signed_success_at']),
            reviewStatus: PaymentReviewStatus::from((string) $row['fact_review_status'])->value,
            refundedAmountMinor: Money::wireNumeric((string) $row['fact_refunded_amount_minor']),
            pendingRefundAmountMinor: Money::wireNumeric((string) $row['fact_pending_refund_amount_minor']),
        );
    }

    private static function moment(string $value): string
    {
        return (new \DateTimeImmutable($value))->format(\DateTimeInterface::RFC3339);
    }

    /**
     * Capture keeps the stored microsecond precision: two captures equal to the
     * second are distinguished by the full value.
     */
    private static function microMoment(mixed $value): ?string
    {
        return null === $value ? null : (new \DateTimeImmutable((string) $value))->format('Y-m-d\TH:i:s.uP');
    }

    /** Accounting and inbox columns store whole seconds. */
    private static function secondMoment(mixed $value): ?string
    {
        return null === $value ? null : self::moment((string) $value);
    }
}
