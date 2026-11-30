<?php

declare(strict_types=1);

namespace App\Payment;

/**
 * Stored financial review state for an attempt whose outcome or money cannot be
 * settled automatically. The resolved states keep the diagnostic trail instead
 * of deleting the attempt.
 */
enum PaymentReviewStatus: string
{
    case NotRequired = 'not_required';
    case Open = 'open';
    case RefundPending = 'refund_pending';
    case ResolvedRefunded = 'resolved_refunded';
    case ResolvedByDecision = 'resolved_by_decision';
}
