<?php

declare(strict_types=1);

namespace App\Payment;

/**
 * Результат сверки одной попытки оплаты.
 *
 * ID попытки и короткий стабильный код причины пригодны для диагностики:
 * они не содержат тела POST, ключа шлюза, секретов или данных участников.
 */
final readonly class PaymentRecovery
{
    public function __construct(
        public string $paymentId,
        public PaymentRecoveryOutcome $outcome,
        public string $reason,
    ) {
    }
}
