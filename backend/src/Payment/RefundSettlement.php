<?php

declare(strict_types=1);

namespace App\Payment;

/**
 * Итог сохранения подтверждённого успеха возврата.
 *
 * `Contradiction` — уведомление или документ шлюза противоречит сохранённой
 * операции: успех не записывается, а платёж получает диагностируемую причину.
 * Остальные случаи — успех записан этим вызовом и уже записан раньше.
 */
enum RefundSettlement: string
{
    case Recorded = 'recorded';
    case AlreadyRecorded = 'already_recorded';
    case Contradiction = 'contradiction';
}
