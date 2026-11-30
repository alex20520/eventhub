<?php

declare(strict_types=1);

namespace App\Payment;

/**
 * Запрос на сохранение намерения возврата.
 *
 * Сумма в целых копейках передаётся вызывающим решением: правило расчёта доли
 * принадлежит отмене и позднему списанию, а не сохранению намерения. Валюта не
 * передаётся — она всегда берётся из списанного платежа.
 */
final readonly class RefundRequest
{
    public function __construct(
        public string $paymentId,
        public RefundReason $reason,
        public ?string $registrationId,
        public int $amountMinor,
    ) {
    }
}
