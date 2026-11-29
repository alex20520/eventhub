<?php

declare(strict_types=1);

namespace App\Registration;

/**
 * Refund amount for one cancelled seat, in integer minor units.
 *
 * Money never becomes a float: the amount is the captured share exactly as the
 * payment snapshot reported it, or zero. A free seat therefore produces
 * `no_refund` with a zero amount, and no amount is ever derived from the
 * current event price.
 */
final readonly class CancellationRefundDecision
{
    private function __construct(
        public CancellationRefundOutcome $outcome,
        public int $refundAmountMinor,
    ) {
    }

    public static function fullRefund(int $capturedShareAmountMinor): self
    {
        return new self(CancellationRefundOutcome::FullRefund, $capturedShareAmountMinor);
    }

    public static function noRefund(): self
    {
        return new self(CancellationRefundOutcome::NoRefund, 0);
    }
}
