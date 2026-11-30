<?php

declare(strict_types=1);

namespace App\Payment;

use App\Payment\Entity\Refund;

/**
 * Результат сохранения намерения возврата.
 *
 * `created` различает новую операцию и повтор уже сохранённой доли. В обоих
 * случаях возвращается та же строка с прежними ключом и телом POST, поэтому
 * потребитель не отправляет независимый возврат.
 */
final readonly class RefundIntentResult
{
    public function __construct(
        public Refund $refund,
        public bool $created,
    ) {
    }
}
