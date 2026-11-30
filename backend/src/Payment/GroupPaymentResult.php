<?php

declare(strict_types=1);

namespace App\Payment;

use App\Payment\DTO\Output\GroupPaymentOutputDTO;

final readonly class GroupPaymentResult
{
    public function __construct(
        public GroupPaymentOutputDTO $payment,
        public int $statusCode,
    ) {
    }
}
