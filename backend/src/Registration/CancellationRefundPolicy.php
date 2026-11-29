<?php

declare(strict_types=1);

namespace App\Registration;

/**
 * Pure, side-effect-free refund rule for one cancelled seat.
 *
 * Inputs are facts only: the moment the seat's share was actually captured, the
 * cancellation moment, the event start stored in the cancellation snapshot and
 * the captured share from the payment attempt. The rule never reads the current
 * event price, the webhook arrival time or the wall clock, so the cancellation
 * command and the payment handler reach the same decision in any order.
 *
 * Only money captured at or before cancellation (`capturedAt <= cancelledAt`) is
 * decided here: the cancellation snapshot's 24-hour window (reused from
 * {@see CancellationRefundWindow}) either returns the whole captured share or
 * nothing. Capture after cancellation refunds the cancelled share regardless of
 * the window and belongs to that rule, which is not implemented here; such input
 * is rejected instead of being silently classified as `no_refund`.
 */
final class CancellationRefundPolicy
{
    /**
     * @param \DateTimeImmutable $capturedAt               exact capture moment of the accounted payment
     * @param \DateTimeImmutable $cancelledAt              exact cancellation moment stored in the snapshot
     * @param \DateTimeImmutable $startsAtAtCancellation   event start saved at cancellation
     * @param int                $capturedShareAmountMinor captured share of this seat, integer minor units
     *
     * @throws \DomainException when money was captured after the cancellation
     */
    public static function decide(
        \DateTimeImmutable $capturedAt,
        \DateTimeImmutable $cancelledAt,
        \DateTimeImmutable $startsAtAtCancellation,
        int $capturedShareAmountMinor,
    ): CancellationRefundDecision {
        if ($capturedAt > $cancelledAt) {
            throw new \DomainException('Capture after cancellation is refunded as the full cancelled share regardless of the 24-hour window; that rule is not part of this policy yet.');
        }

        $window = CancellationRefundWindow::between($cancelledAt, $startsAtAtCancellation);

        if (CancellationRefundWindow::AtOrBefore24Hours === $window && $capturedShareAmountMinor > 0) {
            return CancellationRefundDecision::fullRefund($capturedShareAmountMinor);
        }

        return CancellationRefundDecision::noRefund();
    }
}
