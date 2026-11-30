<?php

declare(strict_types=1);

namespace App\Payment;

/**
 * Result of one stored attempt preparation: the attempt is already committed
 * and no gateway call has happened yet.
 */
final readonly class PreparedPaymentAttempt
{
    public function __construct(
        public string $paymentId,
        public bool $createdHere,
    ) {
    }
}
