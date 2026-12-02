<?php

declare(strict_types=1);

namespace App\Payment;

/** Общее правило продолжения оплаты по единому снимку Payment. */
final class PaymentContinuationAvailability
{
    /** @param array<string, mixed> $row */
    public static function reason(array $row): ?string
    {
        if (null === $row['hold_expires_at']) {
            return 'free';
        }
        if (!in_array($row['hold_active'], [true, 1, '1', 't'], true)) {
            return 'hold_expired';
        }
        if (null !== $row['fact_accounted_at']) {
            return 'payment_already_accounted';
        }
        if (0 !== (int) $row['blocked_attempts']) {
            return 'awaiting_reconciliation';
        }
        if ((int) $row['pending_seats'] < 1) {
            return 'no_pending_seats';
        }

        return null;
    }
}
