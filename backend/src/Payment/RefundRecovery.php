<?php

declare(strict_types=1);

namespace App\Payment;

final readonly class RefundRecovery
{
    public function __construct(
        public string $refundId,
        public RefundRecoveryOutcome $outcome,
        public string $reason,
    ) {
    }
}
