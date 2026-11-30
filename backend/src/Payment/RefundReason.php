<?php

declare(strict_types=1);

namespace App\Payment;

/**
 * Основание возврата, по которому принимается решение.
 *
 * Основание определяет долю платежа и текст описания для шлюза. Оно хранится
 * в неизменяемом виде рядом с ключом доли, чтобы два возврата одинаковой суммы
 * различались по основанию и месту, а не по сумме.
 */
enum RefundReason: string
{
    /** Оплата за места, которые не удалось восстановить после позднего списания. */
    case LateCaptureUnrestored = 'late_capture_unrestored';

    /** Доля места, отменённого после списания в пределах правила 24 часов. */
    case CancelledShare = 'cancelled_share';

    /** Всё списание произошло после начала мероприятия. */
    case CaptureAfterStart = 'capture_after_start';

    /** Полный возврат избыточного успешного платежа группы. */
    case ExcessPayment = 'excess_payment';

    /**
     * Доля платежа, за которую отвечает это основание.
     *
     * Списание после начала и избыточный успех возвращаются платежом целиком;
     * невосстановленные места и отменённые доли — по отдельным местам.
     */
    public function scope(): RefundScope
    {
        return match ($this) {
            self::LateCaptureUnrestored, self::CancelledShare => RefundScope::Seat,
            self::CaptureAfterStart, self::ExcessPayment => RefundScope::Payment,
        };
    }

    /** Письмо положено только автоматическому возврату за невосстановленные места; отмена и избыточная оплата (3.x) — нет. */
    public function requiresRefundNotice(): bool
    {
        return in_array($this, [self::LateCaptureUnrestored, self::CaptureAfterStart], true);
    }

    /**
     * Описание возврата в точном теле POST для шлюза.
     *
     * Текст зависит только от основания, поэтому повтор не пересобирает тело
     * и не меняет его байты.
     */
    public function description(): string
    {
        return match ($this) {
            self::LateCaptureUnrestored => 'Возврат оплаты за невосстановленные места',
            self::CancelledShare => 'Возврат за отменённое место',
            self::CaptureAfterStart => 'Возврат оплаты после начала мероприятия',
            self::ExcessPayment => 'Возврат избыточной оплаты',
        };
    }
}
