<?php

declare(strict_types=1);

namespace App\Payment;

use App\Payment\Entity\Payment;
use App\Payment\Integration\Gateway\GatewayClient;
use App\Payment\Integration\Gateway\GatewayHttpRejection;
use App\Payment\Integration\Gateway\GatewayOutcomeUnknown;
use App\Payment\Integration\Gateway\GatewayPayment;
use App\Payment\Integration\Gateway\GatewayProtocolViolation;
use App\Payment\Repository\PaymentRecoveryRepository;
use App\Payment\Repository\PaymentRepository;
use App\Registration\Repository\SeatLedger;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;

/**
 * Фоновая сверка незавершённых попыток оплаты со шлюзом.
 *
 * При неизвестном внешнем ID повторяет точное тело сохранённого POST
 * с исходным ключом идемпотентности: шлюз возвращает уже созданный платёж,
 * не создавая второй. Затем читает платёж по ID, поскольку ответ повтора POST
 * содержит исходный снимок, а GET сообщает текущее состояние. При известном ID
 * сразу выполняется чтение. Так `timeout_commit`, перезапуск процесса и ранний
 * подписанный webhook обрабатываются в рамках одного внешнего платежа.
 *
 * Обращения к шлюзу выполняются вне транзакции и общей блокировки мероприятия.
 * Сначала читается снимок попытки, затем ответ сохраняется короткой транзакцией
 * с тем же порядком блокировок, что в остальных платёжных сценариях:
 * мероприятие, затем попытка. Под блокировкой сверяются внешний ID и время
 * списания. Противоречие открывает review, не перезаписывая известные факты.
 * Окончательный отказ не переоткрывается, успех не заменяется ожиданием
 * или отказом. Недоступность шлюза оставляет диагностируемое ожидание.
 *
 * Восстановление не меняет сроки брони и места, не подтверждает участников.
 * Оно сохраняет только факты шлюза для последующего применения единственного
 * успеха группы обработчиком подписанных уведомлений.
 *
 * Помимо очереди {@see reconcile()} сервис сверяет поимённо заданные попытки:
 * перед заменой предложения после смены состава нужны именно прежние попытки
 * этой группы, а не произвольная порция общей очереди.
 */
final class ReconcilePaymentAttempts
{
    private const string WAITING_GATEWAY = 'gateway_outcome_unknown';
    private const string WAITING_FINAL = 'attempt_already_final';

    public function __construct(
        private readonly ManagerRegistry $registry,
        private readonly PaymentRecoveryRepository $attempts,
        private readonly PaymentRepository $payments,
        private readonly GatewayClient $gateway,
    ) {
    }

    /**
     * Сверяет одну ограниченную порцию и возвращает безопасный результат по каждой попытке.
     *
     * @return list<PaymentRecovery>
     */
    public function reconcile(int $limit): array
    {
        $results = [];
        foreach ($this->attempts->unfinishedAttemptIds($limit) as $paymentId) {
            $results[] = $this->reconcileAttempt($paymentId);
        }

        return $results;
    }

    /**
     * Проверяет, доказала ли сверка отсутствие неразрешённого исхода.
     *
     * `recovered` — факт шлюза сохранён, в том числе без изменения известных
     * данных. Ожидание по уже окончательной попытке тоже означает, что
     * сверять больше нечего. Остальные результаты оставляют исход неизвестным.
     */
    public function isResolved(PaymentRecovery $recovery): bool
    {
        return PaymentRecoveryOutcome::Recovered === $recovery->outcome
            || (PaymentRecoveryOutcome::Waiting === $recovery->outcome && self::WAITING_FINAL === $recovery->reason);
    }

    /** Сверяет одну указанную попытку вне транзакции и общей блокировки мероприятия. */
    public function reconcileAttempt(string $paymentId): PaymentRecovery
    {
        $attempt = $this->attempts->attempt($paymentId);
        if (null === $attempt) {
            return new PaymentRecovery($paymentId, PaymentRecoveryOutcome::Failed, 'attempt_disappeared');
        }

        try {
            if (null === $attempt['gateway_payment_id']) {
                return $this->replay($attempt);
            }

            return $this->read($paymentId, $attempt['gateway_payment_id']);
        } catch (GatewayOutcomeUnknown) {
            // Таймаут, 5xx и нечитаемый ответ не определяют исход оплаты.
            // Попытка остаётся для следующей сверки со стабильным кодом причины.
            $this->markWaiting($paymentId);

            return new PaymentRecovery($paymentId, PaymentRecoveryOutcome::Waiting, self::WAITING_GATEWAY);
        } catch (GatewayHttpRejection $rejection) {
            return $this->diagnose($paymentId, 'gateway_http_rejection_'.$rejection->httpStatus.': '.$rejection->getMessage());
        } catch (GatewayProtocolViolation $violation) {
            return $this->diagnose($paymentId, 'gateway_protocol_violation: '.$violation->getMessage());
        } catch (\Throwable $error) {
            // Отмечаем проверку и при непредвиденной ошибке, чтобы проблемная
            // строка не блокировала остальные попытки. Если обновить отметку
            // тоже не удалось, сообщаем исходную ошибку.
            $this->checkpointAfterFailure($paymentId);

            // В диагностику попадает только класс ошибки, без параметров SQL,
            // сохранённого тела и ключа шлюза.
            return new PaymentRecovery($paymentId, PaymentRecoveryOutcome::Failed, get_debug_type($error));
        }
    }

    /**
     * Повторяет исходный POST, затем читает созданный им платёж.
     *
     * @param array{id: string, group_id: string, payment_version: int, gateway_payment_id: ?string, idempotency_key: string, request_body: string, amount_minor: int, currency: string} $attempt
     */
    private function replay(array $attempt): PaymentRecovery
    {
        $gatewayPayment = $this->gateway->create(
            $attempt['idempotency_key'],
            $attempt['request_body'],
            $attempt['amount_minor'],
            $attempt['currency'],
            self::metadata($attempt),
        );
        $stored = $this->store($attempt['id'], $gatewayPayment);
        if (null !== $stored) {
            return $stored;
        }

        return $this->read($attempt['id'], $gatewayPayment->id);
    }

    /** Читает текущее состояние платежа, внешний ID которого уже известен. */
    private function read(string $paymentId, string $gatewayPaymentId): PaymentRecovery
    {
        $attempt = $this->attempts->attempt($paymentId);
        if (null === $attempt) {
            return new PaymentRecovery($paymentId, PaymentRecoveryOutcome::Failed, 'attempt_disappeared');
        }
        $gatewayPayment = $this->gateway->get(
            $gatewayPaymentId,
            $attempt['amount_minor'],
            $attempt['currency'],
            self::metadata($attempt),
        );
        $stored = $this->store($paymentId, $gatewayPayment);

        return $stored ?? new PaymentRecovery($paymentId, PaymentRecoveryOutcome::Recovered, 'gateway_payment_read');
    }

    /**
     * Сохраняет проверенный ответ под общей блокировкой мероприятия.
     *
     * После сохранения возвращает null. При противоречии с известными фактами
     * или окончательном статусе попытки возвращает review либо ожидание,
     * не заменяя внешний ID, время списания и окончательный статус.
     */
    private function store(string $paymentId, GatewayPayment $gateway): ?PaymentRecovery
    {
        return $this->withLockedAttempt($paymentId, function (Payment $payment, \DateTimeImmutable $now, array $group, bool $accounted) use ($gateway, $paymentId): ?PaymentRecovery {
            $knownGatewayId = $payment->getGatewayPaymentId();
            if (null !== $knownGatewayId && !hash_equals($knownGatewayId, $gateway->id)) {
                // Два внешних платежа для одной попытки: сохраняем известный ID
                // и оставляем противоречие для диагностики.
                $payment->openReview('gateway_payment_id_conflict: stored '.$knownGatewayId.' answer '.$gateway->id, $now);

                return $this->review($paymentId, 'gateway_payment_id_conflict');
            }

            $status = $payment->getStatus();
            if ('succeeded' === $gateway->status
                && null !== $payment->getCapturedAt()
                && null !== $gateway->capturedAt
                && !$payment->capturedAtIs($gateway->capturedAt)
            ) {
                // Уже записанное время списания не заменяется другим ответом.
                // Например, webhook мог сохраниться во время запроса к шлюзу.
                $payment->openReview('captured_at_conflict', $now);

                return $this->review($paymentId, 'captured_at_conflict');
            }
            if (PaymentStatus::Succeeded === $status) {
                if ('succeeded' !== $gateway->status) {
                    $payment->openReview('gateway_status_conflict: stored succeeded answer '.$gateway->status, $now);

                    return $this->review($paymentId, 'gateway_status_conflict');
                }
                // Успех сохраняется; можно лишь дополнить отсутствующую ссылку
                // или время списания без изменения известных фактов.
                $payment->recordGatewaySucceeded($gateway->id, $gateway->redirectUrl, $gateway->capturedAt, $now);

                return null;
            }
            if (in_array($status, [PaymentStatus::Failed, PaymentStatus::Expired], true)) {
                if ('canceled' === $gateway->status) {
                    // Попытка уже закрыта тем же отказом: повтор ничего
                    // не меняет и не требует review.
                    return new PaymentRecovery($paymentId, PaymentRecoveryOutcome::Waiting, self::WAITING_FINAL);
                }
                $payment->openReview('gateway_status_conflict: stored '.$status->value.' answer '.$gateway->status, $now);

                return $this->review($paymentId, 'gateway_status_conflict');
            }

            match ($gateway->status) {
                'pending' => $payment->recordGatewayPending(
                    $gateway->id,
                    $gateway->redirectUrl ?? throw new \LogicException('A pending gateway payment has no link.'),
                    $now,
                ),
                'succeeded' => $payment->recordGatewaySucceeded($gateway->id, $gateway->redirectUrl, $gateway->capturedAt, $now),
                'canceled' => $payment->recordGatewayDeclined($gateway->id, $gateway->failureCode, $gateway->failureMessage, $gateway->expired, $now),
                default => throw new \LogicException('Unexpected gateway status.'),
            };

            // Сверка продолжается после истечения локальной брони, но
            // не продлевает срок и не оставляет истёкшую ссылку предлагаемой.
            if (PaymentStatus::Pending === $payment->getStatus() && !$this->isCurrentPayable($payment, $group, $now, $accounted)) {
                $payment->releaseOffer($now);
            }

            return null;
        });
    }

    /**
     * Сохраняет неопределённый исход при непригодном ответе шлюза.
     *
     * Переводит `created` в `uncertain`, чтобы checkout и следующая сверка
     * видели неизвестный результат отправки. Известные состояния не меняются.
     */
    private function markWaiting(string $paymentId): void
    {
        $this->withLockedAttempt($paymentId, static function (Payment $payment, \DateTimeImmutable $now): null {
            if (PaymentStatus::Created === $payment->getStatus()) {
                $payment->recordUncertainOutcome($now);
            }

            return null;
        });
    }

    /**
     * Фиксирует противоречие, не меняя деньги, места и известные факты.
     */
    private function diagnose(string $paymentId, string $reason): PaymentRecovery
    {
        $result = $this->withLockedAttempt($paymentId, static function (Payment $payment, \DateTimeImmutable $now) use ($reason): ?PaymentRecovery {
            if (in_array($payment->getStatus(), [PaymentStatus::Failed, PaymentStatus::Expired], true)) {
                // Повторный ответ по окончательно отклонённой старой ссылке
                // ничего не меняет и не требует review.
                return new PaymentRecovery($payment->getId(), PaymentRecoveryOutcome::Waiting, self::WAITING_FINAL);
            }
            if (PaymentStatus::Created === $payment->getStatus()) {
                $payment->recordUncertainOutcome($now);
            }
            $payment->openReview($reason, $now);

            return null;
        });

        return $result ?? new PaymentRecovery($paymentId, PaymentRecoveryOutcome::Review, $this->stableReason($reason));
    }

    private function review(string $paymentId, string $reason): PaymentRecovery
    {
        return new PaymentRecovery($paymentId, PaymentRecoveryOutcome::Review, $reason);
    }

    /** Оставляет только стабильный префикс диагностической причины. */
    private function stableReason(string $reason): string
    {
        return explode(':', $reason, 2)[0];
    }

    /** @param array{id: string, group_id: string, payment_version: int} $attempt */
    private static function metadata(array $attempt): array
    {
        return [
            'order_id' => $attempt['group_id'],
            'payment_attempt_id' => $attempt['id'],
            'payment_version' => (string) $attempt['payment_version'],
        ];
    }

    /** @param array<string, mixed> $group */
    private function isCurrentPayable(Payment $payment, array $group, \DateTimeImmutable $now, bool $accounted): bool
    {
        $holdExpiresAt = null === $group['hold_expires_at'] ? null : new \DateTimeImmutable((string) $group['hold_expires_at']);

        return !$accounted
            && $payment->isOffered()
            && $payment->getPaymentVersion() === (int) $group['payment_version']
            && null !== $holdExpiresAt
            && $holdExpiresAt > $now;
    }

    /**
     * Выполняет короткую транзакцию под общей блокировкой мероприятия.
     *
     * Обработчик получает заблокированную попытку, актуальную группу
     * и признак уже учтённой оплаты группы. Запросов к шлюзу здесь нет.
     *
     * @template T
     * @param callable(Payment, \DateTimeImmutable, array<string, mixed>, bool): T $operation
     * @return T
     */
    private function withLockedAttempt(string $paymentId, callable $operation): mixed
    {
        $em = $this->manager();
        $connection = $em->getConnection();
        $connection->beginTransaction();

        try {
            $context = $this->payments->attemptContext($paymentId);
            if (null === $context) {
                throw new \LogicException('The payment attempt does not exist.');
            }
            $event = (new SeatLedger($connection, $em))->lockEvent((string) $context['event_id']);
            if (null === $event) {
                throw new \LogicException('The event of the payment attempt does not exist.');
            }
            $payment = $em->find(Payment::class, $paymentId);
            if (!$payment instanceof Payment) {
                throw new \LogicException('The payment attempt does not exist.');
            }
            $em->refresh($payment, LockMode::PESSIMISTIC_WRITE);
            $group = $this->payments->group((string) $context['group_id']);
            if (null === $group) {
                throw new \LogicException('The group of the payment attempt does not exist.');
            }
            $accounted = $this->payments->hasAccountedSuccess((string) $context['group_id']);

            $result = $operation($payment, $event->now, $group, $accounted);
            // Любой результат проверки, включая повторное ожидание или review,
            // сдвигает служебную отметку для продвижения очереди.
            // Факты оплаты не меняются, обращений к шлюзу здесь нет.
            $payment->markRecoveryChecked($event->now);
            $em->flush();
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

    /**
     * Пытается сохранить отметку проверки после непредвиденной ошибки шага.
     *
     * Короткая транзакция под блокировкой меняет только служебное время.
     * Ошибка этого обновления не подменяет исходную ошибку шага в диагностике.
     */
    private function checkpointAfterFailure(string $paymentId): void
    {
        try {
            $this->withLockedAttempt($paymentId, static fn (): null => null);
        } catch (\Throwable) {
            // Исходная ошибка уже передаётся в диагностику.
        }
    }

    private function manager(): EntityManagerInterface
    {
        $manager = $this->registry->getManager();
        if (!$manager instanceof EntityManagerInterface) {
            throw new \LogicException('The payment recovery requires the ORM entity manager.');
        }

        return $manager;
    }
}
