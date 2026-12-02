<?php

declare(strict_types=1);

namespace App\Registration;

/**
 * Общая чистая политика возврата доли отменённого места по точным фактам:
 * списанию, отмене, сохранённому началу события и доле из фактической попытки.
 * Текущая цена, время доставки уведомления и часы не участвуют в расчёте.
 *
 * Списание не позднее отмены, включая равенство точных моментов, следует
 * сохранённой границе 24 часов. Списание после отмены возвращается полностью
 * независимо от окна. Порядок доставки уведомлений на решение не влияет.
 */
final class CancellationRefundPolicy
{
    /**
     * @param \DateTimeImmutable $capturedAt               точный момент фактического списания
     * @param \DateTimeImmutable $cancelledAt              точный момент отмены из снимка
     * @param \DateTimeImmutable $startsAtAtCancellation   начало события, сохранённое при отмене
     * @param int                $capturedShareAmountMinor списанная доля места в целых minor units
     */
    public static function decide(
        \DateTimeImmutable $capturedAt,
        \DateTimeImmutable $cancelledAt,
        \DateTimeImmutable $startsAtAtCancellation,
        int $capturedShareAmountMinor,
    ): CancellationRefundDecision {
        if ($capturedAt > $cancelledAt) {
            return CancellationRefundDecision::fullRefund($capturedShareAmountMinor);
        }

        $window = CancellationRefundWindow::between($cancelledAt, $startsAtAtCancellation);

        if (CancellationRefundWindow::AtOrBefore24Hours === $window && $capturedShareAmountMinor > 0) {
            return CancellationRefundDecision::fullRefund($capturedShareAmountMinor);
        }

        return CancellationRefundDecision::noRefund();
    }
}
