<?php

declare(strict_types=1);

namespace App\Payment;

use App\Payment\Entity\Payment;
use App\Payment\Entity\Refund;
use App\Payment\Integration\Gateway\GatewayClient;
use App\Payment\Integration\Gateway\GatewayHttpRejection;
use App\Payment\Integration\Gateway\GatewayOutcomeUnknown;
use App\Payment\Integration\Gateway\GatewayProtocolViolation;
use App\Payment\Repository\RefundRecoveryRepository;
use App\Registration\Repository\SeatLedger;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;

final class RecoverRefunds
{
    private const string WAITING_GATEWAY = 'gateway_outcome_unknown';
    private const string WAITING_FINAL = 'refund_already_final';
    private const string CONTRADICTION = SettleRefund::CONTRADICTION;

    public function __construct(
        private readonly ManagerRegistry $registry,
        private readonly RefundRecoveryRepository $refunds,
        private readonly GatewayClient $gateway,
        private readonly SettleRefund $settle,
    ) {
    }

    /**
     * @return list<RefundRecovery>
     */
    public function recover(int $limit): array
    {
        $results = [];
        foreach ($this->refunds->unsettledRefundIds($limit) as $refundId) {
            $results[] = $this->recoverOne($refundId);
        }

        return $results;
    }

    private function recoverOne(string $refundId): RefundRecovery
    {
        $refund = $this->refunds->refund($refundId);
        if (null === $refund) {
            return new RefundRecovery($refundId, RefundRecoveryOutcome::Failed, 'refund_disappeared');
        }
        if (!in_array($refund['status'], [RefundStatus::Reserved->value, RefundStatus::Uncertain->value], true)) {
            return new RefundRecovery($refundId, RefundRecoveryOutcome::Recovered, self::WAITING_FINAL);
        }

        $problem = $this->snapshotProblem($refund);
        if (null !== $problem) {
            return $this->diagnose($refundId, $problem);
        }

        try {
            return null === $refund['gateway_refund_id']
                ? $this->replay($refund)
                : $this->read($refund['id'], $refund['gateway_refund_id']);
        } catch (GatewayOutcomeUnknown) {
            $this->markWaiting($refundId);

            return new RefundRecovery($refundId, RefundRecoveryOutcome::Waiting, self::WAITING_GATEWAY);
        } catch (GatewayHttpRejection $rejection) {
            return $this->diagnose($refundId, 'refund_gateway_http_rejection_'.$rejection->httpStatus);
        } catch (GatewayProtocolViolation) {
            return $this->diagnose($refundId, self::CONTRADICTION);
        } catch (\Throwable $error) {
            $this->checkpointAfterFailure($refundId);

            return new RefundRecovery($refundId, RefundRecoveryOutcome::Failed, get_debug_type($error));
        }
    }

    /**
     * @param array{id: string, payment_status: string, gateway_payment_id: ?string, amount_minor: int, currency: string, idempotency_key: string, request_body: string, gateway_refund_id: ?string, status: string} $refund
     */
    private function replay(array $refund): RefundRecovery
    {
        $answer = $this->gateway->createRefund(
            $refund['idempotency_key'],
            $refund['request_body'],
            (string) $refund['gateway_payment_id'],
            $refund['amount_minor'],
            $refund['currency'],
        );
        $linked = $this->link($refund['id'], $answer->id);
        if (null !== $linked) {
            return $linked;
        }

        return $this->read($refund['id'], $answer->id);
    }

    private function read(string $refundId, string $gatewayRefundId): RefundRecovery
    {
        $refund = $this->refunds->refund($refundId);
        if (null === $refund) {
            return new RefundRecovery($refundId, RefundRecoveryOutcome::Failed, 'refund_disappeared');
        }
        $answer = $this->gateway->getRefund(
            $gatewayRefundId,
            (string) $refund['gateway_payment_id'],
            $refund['amount_minor'],
            $refund['currency'],
        );

        $stored = $this->storeSuccess($refundId, $answer->id);

        return $stored ?? new RefundRecovery($refundId, RefundRecoveryOutcome::Recovered, 'gateway_refund_read');
    }

    /**
     * Связывает сохранённую операцию с внешним ID из ответа POST.
     *
     * Ответ приходит после ожидания шлюза, поэтому строку и платёж перечитываем под
     * блокировкой: операцию мог завершить перекрывшийся исполнитель, и его итог не
     * переоткрывается запоздавшим идемпотентным ответом.
     */
    private function link(string $refundId, string $gatewayRefundId): ?RefundRecovery
    {
        return $this->withLockedRefund($refundId, function (Payment $payment, Refund $refund, \DateTimeImmutable $now) use ($gatewayRefundId, $refundId): ?RefundRecovery {
            $known = $refund->getGatewayRefundId();
            if (null !== $known && !hash_equals($known, $gatewayRefundId)) {
                $payment->requireRefundFollowUp(self::CONTRADICTION.': stored '.$known, $now);

                return new RefundRecovery($refundId, RefundRecoveryOutcome::Review, self::CONTRADICTION);
            }
            if (!in_array($refund->getStatus(), [RefundStatus::Reserved, RefundStatus::Uncertain], true)) {
                return new RefundRecovery($refundId, RefundRecoveryOutcome::Recovered, self::WAITING_FINAL);
            }
            $refund->linkGatewayRefundId($gatewayRefundId, $now);
            $payment->requireRefundFollowUp('refund_result_pending', $now);

            return null;
        });
    }

    private function storeSuccess(string $refundId, string $gatewayRefundId): ?RefundRecovery
    {
        return $this->withLockedRefund($refundId, function (Payment $payment, Refund $refund, \DateTimeImmutable $now) use ($gatewayRefundId, $refundId): ?RefundRecovery {
            $settled = $this->settle->settle($payment, $refund, $gatewayRefundId, $now);

            return RefundSettlement::Contradiction === $settled
                ? new RefundRecovery($refundId, RefundRecoveryOutcome::Review, self::CONTRADICTION)
                : null;
        });
    }

    private function markWaiting(string $refundId): void
    {
        $this->withLockedRefund($refundId, function (Payment $payment, Refund $refund, \DateTimeImmutable $now): null {
            if (!in_array($refund->getStatus(), [RefundStatus::Reserved, RefundStatus::Uncertain], true)) {
                return null;
            }
            $refund->markOutcomeUnknown($now);
            $payment->requireRefundFollowUp(self::WAITING_GATEWAY, $now);

            return null;
        });
    }

    private function diagnose(string $refundId, string $reason): RefundRecovery
    {
        $result = $this->withLockedRefund($refundId, function (Payment $payment, Refund $refund, \DateTimeImmutable $now) use ($reason): ?RefundRecovery {
            if (!in_array($refund->getStatus(), [RefundStatus::Reserved, RefundStatus::Uncertain], true)) {
                return new RefundRecovery($refund->getId(), RefundRecoveryOutcome::Recovered, self::WAITING_FINAL);
            }
            $refund->markOutcomeUnknown($now);
            $payment->requireRefundFollowUp($reason, $now);

            return null;
        });

        return $result ?? new RefundRecovery($refundId, RefundRecoveryOutcome::Review, self::stableReason($reason));
    }

    private function stableReason(string $reason): string
    {
        return explode(':', $reason, 2)[0];
    }

    /**
     * @param array{payment_status: string, gateway_payment_id: ?string, payment_amount_minor: int, payment_currency: string, amount_minor: int, currency: string, request_body: string} $refund
     */
    private function snapshotProblem(array $refund): ?string
    {
        if (PaymentStatus::Succeeded->value !== $refund['payment_status'] || null === $refund['gateway_payment_id']) {
            return 'refund_snapshot_invalid: payment_not_captured';
        }
        if ($refund['amount_minor'] <= 0
            || $refund['amount_minor'] > $refund['payment_amount_minor']
            || $refund['currency'] !== $refund['payment_currency']
        ) {
            return 'refund_snapshot_invalid: amount_out_of_bounds';
        }
        try {
            $body = json_decode($refund['request_body'], true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return 'refund_snapshot_invalid: request_body_unreadable';
        }
        if (!is_array($body)
            || !is_array($body['amount'] ?? null)
            || ($body['payment_id'] ?? null) !== $refund['gateway_payment_id']
            || ($body['amount']['value'] ?? null) !== Money::decimal($refund['amount_minor'])
            || ($body['amount']['currency'] ?? null) !== $refund['currency']
        ) {
            return 'refund_snapshot_invalid: request_body_mismatch';
        }

        return null;
    }

    /**
     * @template T
     * @param callable(Payment, Refund, \DateTimeImmutable): T $operation
     * @return T
     */
    private function withLockedRefund(string $refundId, callable $operation): mixed
    {
        $manager = $this->manager();
        $connection = $manager->getConnection();
        $connection->beginTransaction();

        try {
            $snapshot = $this->refunds->refund($refundId);
            if (null === $snapshot) {
                throw new \LogicException('The refund intent does not exist.');
            }
            $payment = $manager->find(Payment::class, $snapshot['payment_id']);
            if (!$payment instanceof Payment) {
                throw new \LogicException('The payment of the refund intent does not exist.');
            }
            $manager->refresh($payment, LockMode::PESSIMISTIC_WRITE);
            $refund = $manager->find(Refund::class, $refundId);
            if (!$refund instanceof Refund) {
                throw new \LogicException('The refund intent does not exist.');
            }
            $manager->refresh($refund, LockMode::PESSIMISTIC_WRITE);
            if ($refund->getPayment()->getId() !== $payment->getId()) {
                throw new \LogicException('The refund intent belongs to another payment.');
            }

            $result = $operation($payment, $refund, (new SeatLedger($connection, $manager))->currentTime());
            $manager->flush();
            $connection->commit();

            return $result;
        } catch (\Throwable $error) {
            if ($connection->isTransactionActive()) {
                $connection->rollBack();
            }
            $this->registry->resetManager();

            throw $error;
        }
    }

    private function checkpointAfterFailure(string $refundId): void
    {
        try {
            $this->withLockedRefund($refundId, static function (Payment $payment, Refund $refund, \DateTimeImmutable $now): null {
                // Двигает очередь, чтобы упавшая строка не блокировала остальные.
                $refund->markRecoveryChecked($now);

                return null;
            });
        } catch (\Throwable) {
            // Исходная ошибка шага важнее ошибки отметки.
        }
    }

    private function manager(): EntityManagerInterface
    {
        $manager = $this->registry->getManager();
        if (!$manager instanceof EntityManagerInterface) {
            throw new \LogicException('The refund executor requires the ORM entity manager.');
        }

        return $manager;
    }
}
