<?php

declare(strict_types=1);

namespace App\Payment\Integration\Gateway;

final readonly class GatewayRefund
{
    public const string STATUS_SUCCEEDED = 'succeeded';

    public function __construct(
        public string $id,
        public string $paymentId,
        public string $status,
        public int $amountMinor,
        public string $currency,
    ) {
    }
}
