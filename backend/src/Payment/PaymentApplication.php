<?php

declare(strict_types=1);

namespace App\Payment;

/**
 * The result of applying one accepted notification.
 *
 * The gateway event id and a short stable reason are safe operation
 * diagnostics: they identify the inbox row and the rule that was used, and they
 * never repeat the signed body, the signature or participant data.
 */
final readonly class PaymentApplication
{
    public function __construct(
        public string $gatewayEventId,
        public PaymentApplicationOutcome $outcome,
        public string $reason,
    ) {
    }
}
