<?php

declare(strict_types=1);

namespace App\Payment;

/**
 * Исход одного шага сверки незавершённой попытки.
 *
 * `recovered`: ответ шлюза сохранён, в том числе без изменения известных фактов.
 * `waiting`: исход остаётся неизвестным и попытка требует дальнейшей сверки.
 * `review`: ответ противоречит сохранённым данным; противоречие диагностируется,
 * а известные факты не перезаписываются. `failed`: непредвиденная ошибка шага.
 */
enum PaymentRecoveryOutcome: string
{
    case Recovered = 'recovered';
    case Waiting = 'waiting';
    case Review = 'review';
    case Failed = 'failed';
}
