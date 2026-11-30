<?php

declare(strict_types=1);

namespace App\Payment;

/**
 * Отказ сохранить намерение возврата.
 *
 * Отказ означает, что деньги и места не менялись: строка возврата не создана,
 * а вызывающая транзакция может быть откачена целиком. Причина передаётся
 * стабильным кодом, поэтому диагностика не зависит от текста сообщения.
 */
final class RefundRejected extends \DomainException
{
    private function __construct(
        public readonly string $reason,
        string $message,
    ) {
        parent::__construct($message);
    }

    public static function paymentNotFound(): self
    {
        return new self('refund_payment_not_found', 'Платёж для возврата не найден.');
    }

    public static function paymentNotCaptured(): self
    {
        return new self('refund_payment_not_captured', 'Возврат возможен только по списанному платежу с известным внешним ID.');
    }

    public static function invalidAmount(int $amountMinor): self
    {
        return new self('refund_invalid_amount', 'Сумма возврата должна быть больше нуля, получено '.$amountMinor.'.');
    }

    public static function scopeMismatch(RefundReason $reason, ?string $registrationId): self
    {
        return new self(
            'refund_scope_mismatch',
            'Основание '.$reason->value.' не соответствует доле платежа (место: '.($registrationId ?? 'нет').').',
        );
    }

    public static function shareNotInPayment(string $registrationId): self
    {
        return new self('refund_share_not_in_payment', 'Место '.$registrationId.' отсутствует в разбивке этого платежа.');
    }

    public static function amountExceedsShare(int $amountMinor, int $shareAmountMinor): self
    {
        return new self(
            'refund_amount_exceeds_share',
            'Возврат '.$amountMinor.' больше списанной доли места '.$shareAmountMinor.'.',
        );
    }

    public static function amountExceedsSeatShare(int $amountMinor, int $shareAmountMinor, int $assignedMinor): self
    {
        return new self(
            'refund_amount_exceeds_seat_share',
            'Сумма назначенных возвратов по месту '.$assignedMinor.' и нового '.$amountMinor.' превышает списанную долю '.$shareAmountMinor.'.',
        );
    }

    public static function wholePaymentAmountMismatch(int $amountMinor, int $paymentAmountMinor): self
    {
        return new self(
            'refund_whole_payment_amount_mismatch',
            'Полный возврат платежа равен списанной сумме '.$paymentAmountMinor.', получено '.$amountMinor.'.',
        );
    }

    public static function wholePaymentOverlapsAssignedRefunds(): self
    {
        return new self(
            'refund_whole_payment_overlaps_assigned',
            'Полный возврат платежа несовместим с уже назначенными возвратами долей.',
        );
    }

    public static function shareExcludedByWholePaymentRefund(): self
    {
        return new self(
            'refund_share_excluded_by_whole_payment',
            'По платежу назначен полный возврат, отдельные возвраты долей не создаются.',
        );
    }

    public static function amountExceedsPayment(int $amountMinor, int $paymentAmountMinor, int $assignedMinor): self
    {
        return new self(
            'refund_amount_exceeds_payment',
            'Сумма назначенных возвратов '.$assignedMinor.' и нового '.$amountMinor.' превышает списанное '.$paymentAmountMinor.'.',
        );
    }

    public static function sameShareWithDifferentAmount(int $storedMinor, int $requestedMinor): self
    {
        return new self(
            'refund_share_amount_conflict',
            'По этой доле уже сохранён возврат '.$storedMinor.', повтор запрашивает '.$requestedMinor.'.',
        );
    }
}
