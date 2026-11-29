<?php

declare(strict_types=1);

namespace App\Registration;

/**
 * Financial consequence of cancelling one seat for money captured before it.
 *
 * It reuses the two documented refund states of the participant contract and
 * describes the decision only; executing the refund stays with Payment.
 */
enum CancellationRefundOutcome: string
{
    case FullRefund = 'full_refund';
    case NoRefund = 'no_refund';
}
