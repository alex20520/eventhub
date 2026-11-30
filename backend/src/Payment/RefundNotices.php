<?php

declare(strict_types=1);

namespace App\Payment;

use App\Notification\EmailQueue;
use App\Payment\Entity\Payment;
use App\Payment\Entity\Refund;
use App\Payment\Repository\RefundRepository;

/**
 * Задача письма «Оплата возвращена» для подтверждённого автоматического возврата.
 *
 * Вызывается общим переходом {@see SettleRefund} в его транзакции: откат не
 * оставляет ни возврата, ни письма. Ключ дедупликации — сама операция возврата,
 * поэтому повтор результата не ставит вторую задачу.
 */
final readonly class RefundNotices
{
    public const string TEMPLATE = 'payment_refunded';

    public function __construct(
        private EmailQueue $emails,
        private RefundRepository $refunds,
    ) {
    }

    public function queueFor(Payment $payment, Refund $refund): void
    {
        if (!$refund->getReason()->requiresRefundNotice()) {
            return;
        }

        $context = $this->refunds->noticeContext($payment->getId());
        if (null === $context) {
            throw new \LogicException('Письмо о возврате требует сохранённых мероприятия и плательщика.');
        }

        $this->emails->enqueue(
            'refund:'.$refund->getId().':completed',
            $context['recipient_email'],
            self::TEMPLATE,
            [
                'refund_id' => $refund->getId(),
                'event_id' => $context['event_id'],
                'event_title' => $context['event_title'],
                // Абсолютный момент с поясом мероприятия: worker печатает местное время из него же.
                'starts_at' => (new \DateTimeImmutable($context['starts_at']))
                    ->setTimezone(new \DateTimeZone($context['timezone']))
                    ->format(\DateTimeInterface::ATOM),
                'timezone' => $context['timezone'],
                'amount' => Money::decimal($refund->getAmountMinor()),
                'currency' => $refund->getCurrency(),
            ],
        );
    }
}
