<?php

declare(strict_types=1);

namespace App\Payment;

use App\Payment\Entity\Payment;
use App\Payment\Entity\Refund;
use App\Payment\Repository\RefundRecoveryRepository;

/**
 * Записывает подтверждённый успех возврата и итог по возвратам платежа.
 *
 * Один переход выполняют два пути — исполнитель возвратов и worker уведомлений,
 * поэтому правило живёт здесь. Транзакцию и блокировки держит вызывающий; известный
 * другой внешний ID — противоречие, а не новый результат. Повторный успех по уже
 * подтверждённой строке ничего не меняет и не ставит второе письмо.
 */
final readonly class SettleRefund
{
    public const string CONTRADICTION = 'refund_gateway_contradiction';

    public const string PENDING = 'refund_result_pending';

    public const string RESOLVED = 'all_assigned_refunds_succeeded';

    public function __construct(
        private RefundRecoveryRepository $refunds,
        private RefundNotices $notices,
    ) {
    }

    public function settle(
        Payment $payment,
        Refund $refund,
        string $gatewayRefundId,
        \DateTimeImmutable $now,
    ): RefundSettlement {
        $known = $refund->getGatewayRefundId();
        if (null !== $known && !hash_equals($known, $gatewayRefundId)) {
            $payment->requireRefundFollowUp(self::CONTRADICTION.': stored '.$known, $now);

            return RefundSettlement::Contradiction;
        }
        if (RefundStatus::Succeeded === $refund->getStatus()) {
            return RefundSettlement::AlreadyRecorded;
        }

        $refund->recordGatewaySucceeded($gatewayRefundId, $now);
        $this->notices->queueFor($payment, $refund);
        if ($this->refunds->hasOtherUnsettledRefunds($payment->getId(), $refund->getId())) {
            $payment->requireRefundFollowUp(self::PENDING.': another refund awaits its result', $now);
        } else {
            $payment->resolveRefunds(self::RESOLVED, $now);
        }

        return RefundSettlement::Recorded;
    }
}
