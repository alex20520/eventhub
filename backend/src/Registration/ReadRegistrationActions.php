<?php

declare(strict_types=1);

namespace App\Registration;

use App\Payment\Money;
use App\Payment\PaymentReviewStatus;
use App\Payment\PaymentStatus;
use App\Payment\RefundStatus;
use App\Registration\DTO\Output\CancellationConsequenceOutputDTO;
use App\Registration\DTO\Output\CancellationPaymentOutputDTO;
use App\Registration\DTO\Output\CancellationRefundOutputDTO;
use App\Registration\DTO\Output\RegistrationActionsOutputDTO;
use App\Registration\DTO\Output\RegistrationCancelActionOutputDTO;
use App\Registration\DTO\Output\RegistrationPayActionOutputDTO;

/** Проекция только уже доступных мест и сохранённых фактов Payment. */
final readonly class ReadRegistrationActions
{
    public function __construct(private ReadCancellationFinancialState $financial)
    {
    }

    /** @param list<array<string, mixed>> $rows
     *  @return list<array<string, mixed>>
     */
    public function enrich(array $rows): array
    {
        $rows = $this->financial->enrich($rows);
        foreach ($rows as &$row) {
            if (null === $row['registration_id']) {
                continue;
            }
            $now = new \DateTimeImmutable($row['preview_at']);
            $startsAt = new \DateTimeImmutable($row['starts_at']);
            $hold = null === $row['hold_expires_at'] ? null : new \DateTimeImmutable($row['hold_expires_at']);
            // Статус выдачи остаётся секундной проекцией; допустимость команды
            // считается по сохранённому статусу и отдельному точному preview.
            $reason = CancellationAvailability::reason($row['status'], $hold, $startsAt, $now);
            $row['actions'] = new RegistrationActionsOutputDTO(new RegistrationCancelActionOutputDTO(
                null === $reason, $reason,
                CancellationAvailability::cutoffAt($startsAt)->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.uP'),
                null === $reason ? $this->consequence($row, $now, $startsAt) : null,
            ), RegistrationPayActionOutputDTO::fromSnapshot($row['payment_continuation'] ?? null));
        }

        return $rows;
    }

    /** @param array<string, mixed> $row */
    private function consequence(array $row, \DateTimeImmutable $now, \DateTimeImmutable $startsAt): CancellationConsequenceOutputDTO
    {
        if (0 === (int) $row['price_amount_minor']) {
            return new CancellationConsequenceOutputDTO('not_required', 'free_seat', 0, null);
        }
        $accounted = null;
        foreach ($row['payment'] ?? [] as $payment) {
            if (null !== $payment->accountedAt && null !== $payment->capturedAt) {
                $accounted = $payment;
                continue;
            }
            // Возвращённый excess остаётся succeeded. Итога сверки мало:
            // подтверждённые возвраты должны покрывать именно долю этого места.
            if (PaymentStatus::Succeeded->value === $payment->status && null !== $payment->capturedAt
                && PaymentReviewStatus::ResolvedRefunded->value === $payment->reviewStatus
                && $this->shareIsRefunded($payment, $row['refund'] ?? [])) {
                continue;
            }
            if (null !== $payment->accountedAt || null !== $payment->capturedAt || null !== $payment->signedSuccessReceivedAt
                || in_array($payment->reviewStatus, [PaymentReviewStatus::Open->value, PaymentReviewStatus::RefundPending->value], true)
                || in_array($payment->status, [PaymentStatus::Created->value, PaymentStatus::Uncertain->value, PaymentStatus::Pending->value, PaymentStatus::Succeeded->value], true)) {
                return new CancellationConsequenceOutputDTO('awaiting_reconciliation', null, null, $row['price_currency']);
            }
        }
        if (!$accounted instanceof CancellationPaymentOutputDTO) {
            return new CancellationConsequenceOutputDTO('not_required', 'unpaid', 0, $row['price_currency']);
        }
        $capturedAt = new \DateTimeImmutable($accounted->capturedAt);
        $share = (int) $accounted->amountMinor;
        $decision = CancellationRefundPolicy::decide($capturedAt, $now, $startsAt, $share);

        return new CancellationConsequenceOutputDTO(
            $decision->outcome->value,
            CancellationRefundOutcome::NoRefund === $decision->outcome ? 'less_than_24_hours' : null,
            Money::wire($decision->refundAmountMinor), $accounted->currency,
        );
    }

    /** @param list<CancellationRefundOutputDTO> $refunds */
    private function shareIsRefunded(CancellationPaymentOutputDTO $payment, array $refunds): bool
    {
        $remaining = (int) $payment->amountMinor;
        foreach ($refunds as $refund) {
            if ($refund->paymentId === $payment->paymentId && RefundStatus::Succeeded->value === $refund->status) {
                $remaining -= min($remaining, (int) $refund->amountMinor);
            }
        }

        return 0 === $remaining;
    }
}
