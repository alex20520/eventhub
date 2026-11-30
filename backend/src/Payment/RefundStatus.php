<?php

declare(strict_types=1);

namespace App\Payment;

/**
 * Состояние одной операции возврата.
 *
 * `Reserved` — намерение сохранено с устойчивым ключом и точным телом POST,
 * внешний запрос ещё не отправлен. `Uncertain` — POST отправлен, исход
 * неизвестен (например, `timeout_commit`), поэтому повтор воспроизводит
 * сохранённые ключ и тело. `Succeeded` — шлюз подтвердил возврат по его
 * внешнему `refund.id`. `Failed` — шлюз окончательно отказал: деньги не
 * возвращены, поэтому такая сумма не учитывается в ограничении по платежу.
 */
enum RefundStatus: string
{
    case Reserved = 'reserved';
    case Uncertain = 'uncertain';
    case Succeeded = 'succeeded';
    case Failed = 'failed';

    /**
     * Состояния, суммы которых уже назначены или выполнены.
     *
     * Сумма таких возвратов вместе с новым намерением не может превысить
     * списанную сумму платежа.
     *
     * @return list<self>
     */
    public static function countingAgainstPayment(): array
    {
        return [self::Reserved, self::Uncertain, self::Succeeded];
    }
}
