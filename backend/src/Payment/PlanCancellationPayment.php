<?php

declare(strict_types=1);

namespace App\Payment;

use App\Payment\Entity\Payment;
use App\Payment\Repository\PaymentRepository;
use App\Registration\CancellationRefundDecision;
use App\Registration\CancellationRefundPolicy;
use App\Registration\Entity\RegistrationCancellation;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;

/** Сохраняет финансовую работу в транзакции отмены, без шлюза и SMTP. */
final readonly class PlanCancellationPayment
{
    public function __construct(
        private ManagerRegistry $registry,
        private PaymentRepository $payments,
        private ReserveRefundIntent $refunds,
    ) {
    }

    public function plan(RegistrationCancellation $cancellation): void
    {
        $manager = $this->registry->getManager();
        if (!$manager instanceof EntityManagerInterface || !$manager->getConnection()->isTransactionActive()) {
            throw new \LogicException('Финансовое задание требует транзакции отмены под блокировкой мероприятия.');
        }

        $seat = $cancellation->getRegistration();
        $paymentId = $this->payments->accountedPaymentId($seat->getGroup()->getId());
        if (null === $paymentId) {
            // Сохранённые created/uncertain/pending уже служат заданиями
            // app:payment:reconcile, включая снятые предложения. Снимок отмены
            // фиксируется с ними; отсутствие webhook не доказывает отказ.
            // Успех применяет Payment по подписанному уведомлению.
            return;
        }

        $payment = $manager->find(Payment::class, $paymentId);
        if (!$payment instanceof Payment) {
            throw new \LogicException('Учитываемый платёж не найден.');
        }
        $manager->refresh($payment, LockMode::PESSIMISTIC_WRITE);
        $capturedAt = $payment->getCapturedAt();
        if (null === $capturedAt) {
            throw new \LogicException('Учитываемый платёж не содержит времени списания.');
        }

        foreach ($this->payments->attemptSeats($paymentId) as $share) {
            if ($share['registration_id'] !== $seat->getId()) {
                continue;
            }
            $decision = $capturedAt > $cancellation->getCancelledAt()
                ? CancellationRefundDecision::fullRefund($share['snapshot_amount_minor'])
                : CancellationRefundPolicy::decide(
                    $capturedAt,
                    $cancellation->getCancelledAt(),
                    $cancellation->getStartsAtAtCancellation(),
                    $share['snapshot_amount_minor'],
                );
            if ($decision->refundAmountMinor > 0) {
                $this->refunds->reserve(new RefundRequest(
                    $paymentId, RefundReason::CancelledShare, $seat->getId(), $decision->refundAmountMinor,
                ));
            }

            return;
        }
    }
}
