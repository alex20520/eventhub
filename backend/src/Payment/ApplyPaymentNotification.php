<?php

declare(strict_types=1);

namespace App\Payment;

use App\Notification\EmailQueue;
use App\Payment\DTO\Input\GatewayNotificationInputDTO;
use App\Payment\Entity\Payment;
use App\Payment\Entity\Refund;
use App\Payment\Repository\PaymentRepository;
use App\Payment\Repository\PaymentWebhookInbox;
use App\Payment\Repository\RefundRecoveryRepository;
use App\Registration\CancellationRefundDecision;
use App\Registration\CancellationRefundPolicy;
use App\Registration\Entity\Registration;
use App\Registration\Entity\RegistrationHistory;
use App\Registration\LockedEvent;
use App\Registration\RegistrationStatus;
use App\Registration\Repository\SeatLedger;
use App\Registration\RepresentativeLimit;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Component\Serializer\Encoder\JsonDecode;
use Symfony\Component\Serializer\SerializerInterface;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * Применяет принятое уведомление шлюза к сохранённым деньгам и местам.
 *
 * Успех группы учитывается один: выбирается наименьшее время списания, остальные
 * успешные платежи возвращаются целиком.
 *
 * Результат возврата сопоставляется сохранённой операции только по внешнему
 * `refund.id`: два возврата одного платежа могут совпадать по сумме, поэтому
 * платёж и сумма операцию не определяют.
 */
final class ApplyPaymentNotification
{
    /** Исход конкурента ещё не доказан; этим же кодом отложены строки до 3.2. */
    public const string DEFERRED_COMPETING_ATTEMPT = 'competing_attempt_requires_task_3_2';

    /** Победитель известен: места подтвердит только его подписанное уведомление. */
    public const string DEFERRED_COMPETING_WINNER = 'competing_winner_notification_pending';

    public const string DEFERRED_LATE_CAPTURE = 'late_capture_requires_task_2_1';

    public const string DEFERRED_EXPIRED_HOLD = 'hold_expired_requires_task_2_1';

    public const string DEFERRED_RELEASED_SEAT = 'released_seat_requires_task_2_1';

    public const string DEFERRED_COMPOSITION_CHANGED = 'composition_changed_requires_task_3_1';

    /** Результат возврата, для внешнего `refund.id` которого ещё нет сохранённой строки возврата. */
    public const string DEFERRED_REFUND_ID_NOT_MAPPED = 'refund_gateway_id_not_linked';

    /** Причина того же ожидания до 2.7: строки, принятые раньше, должны быть переоценены. */
    private const string LEGACY_DEFERRED_REFUND = 'refund_application_requires_task_2_7';

    public function __construct(
        private readonly ManagerRegistry $registry,
        private readonly PaymentRepository $payments,
        private readonly PaymentWebhookInbox $inbox,
        private readonly RefundRecoveryRepository $refundRows,
        private readonly SettleRefund $settleRefund,
        private readonly ReserveRefundIntent $refunds,
        private readonly ReconcilePaymentAttempts $reconcile,
        private readonly EmailQueue $emails,
        private readonly SerializerInterface $serializer,
        private readonly ValidatorInterface $validator,
    ) {
    }

    public function applyNext(): ?PaymentApplication
    {
        $candidate = $this->inbox->nextPending(self::reprocessableDeferrals(), self::DEFERRED_REFUND_ID_NOT_MAPPED);
        if (null === $candidate) {
            return null;
        }

        // Ответ шлюза читается до транзакции применения: внешние вызовы под
        // общей блокировкой мероприятия запрещены.
        try {
            $competitorCheck = $this->reconcileCompetitors($candidate);
        } catch (\Throwable $error) {
            $this->registry->resetManager();

            return $this->recordFailure($candidate, $error);
        }

        $manager = $this->manager();
        $connection = $manager->getConnection();
        $connection->beginTransaction();

        try {
            $application = $this->apply($candidate, $manager, $competitorCheck);
            $manager->flush();
            $connection->commit();

            return $application;
        } catch (\Throwable $error) {
            if ($connection->isTransactionActive()) {
                $connection->rollBack();
            }
            // The same lazy manager is restored for the next call, as the other
            // payment use cases do after a rolled-back transition.
            $this->registry->resetManager();

            return $this->recordFailure($candidate, $error);
        }
    }

    /**
     * Сверяет прочие попытки группы, исход которых ещё не доказан.
     *
     * @param array{id: string, gateway_event_id: string, event_type: string, payment_id: ?string, gateway_payment_id: string, gateway_refund_id: ?string, raw_body_hex: string, received_at: string} $candidate
     *
     * @return array{started_at: \DateTimeImmutable, verified: list<string>}|null null, если сверки не было
     */
    private function reconcileCompetitors(array $candidate): ?array
    {
        if (PaymentWebhookEventType::PaymentSucceeded->value !== $candidate['event_type'] || null === $candidate['payment_id']) {
            return null;
        }
        $context = $this->payments->attemptContext($candidate['payment_id']);
        if (null === $context || $this->payments->hasAccountedSuccess((string) $context['group_id'])) {
            return null;
        }
        $attempts = [];
        foreach ($this->payments->competingAttempts((string) $context['group_id']) as $attempt) {
            if ($attempt['id'] !== $candidate['payment_id'] && self::outcomeIsOpen($attempt)) {
                $attempts[] = $attempt['id'];
            }
        }
        if ([] === $attempts) {
            return null;
        }
        $startedAt = $this->payments->clockNow();
        $verified = [];
        foreach ($attempts as $attemptId) {
            // Доказанным считается только ответ шлюза: без него исход остаётся
            // неизвестным, даже если сверка не удалась.
            if ($this->reconcile->isResolved($this->reconcile->reconcileAttempt($attemptId))) {
                $verified[] = $attemptId;
            }
        }

        return ['started_at' => $startedAt, 'verified' => $verified];
    }

    /**
     * @param array{id: string, gateway_event_id: string, event_type: string, payment_id: ?string, gateway_payment_id: string, gateway_refund_id: ?string, raw_body_hex: string, received_at: string} $candidate
     * @param array{started_at: \DateTimeImmutable, verified: list<string>}|null                                                                                                                  $competitorCheck
     */
    private function apply(array $candidate, EntityManagerInterface $manager, ?array $competitorCheck): PaymentApplication
    {
        $notification = $this->readSignedDocument($candidate['raw_body_hex']);
        $storedEventType = PaymentWebhookEventType::tryFrom($candidate['event_type']);
        if (null === $storedEventType || $storedEventType !== $notification->eventType) {
            throw PaymentApplicationRejected::storedEventMismatch();
        }

        if (PaymentWebhookEventType::RefundSucceeded === $notification->eventType) {
            return $this->applyRefund($candidate, $notification, $manager);
        }

        // An early notification is matched by the attempt metadata it repeats,
        // because it may have arrived before the creation answer stored the
        // external payment id.
        $paymentId = $candidate['payment_id'] ?? $notification->attemptId;
        if (null === $paymentId) {
            throw PaymentApplicationRejected::attemptNotFound();
        }
        $context = $this->payments->attemptContext($paymentId);
        if (null === $context) {
            throw PaymentApplicationRejected::attemptNotFound();
        }

        // Lock order: shared event row, then the attempt, then the notification.
        $ledger = new SeatLedger($manager->getConnection(), $manager);
        $event = $ledger->lockEvent((string) $context['event_id']);
        if (null === $event) {
            throw PaymentApplicationRejected::groupNotFound();
        }
        $payment = $manager->find(Payment::class, $paymentId);
        if (!$payment instanceof Payment) {
            throw PaymentApplicationRejected::attemptNotFound();
        }
        $manager->refresh($payment, LockMode::PESSIMISTIC_WRITE);

        $row = $this->lockNotification($candidate);
        if ($row instanceof PaymentApplication) {
            return $row;
        }

        $this->verifyAgainstLockedAttempt($payment, $context, $notification);
        $this->inbox->associateAttempt($row['id'], $payment->getId());

        return match ($notification->eventType) {
            PaymentWebhookEventType::PaymentSucceeded => $this->applySuccess($row, $payment, $notification, $event, $context, $manager, $ledger, $competitorCheck),
            PaymentWebhookEventType::PaymentCanceled => $this->applyCanceled($row, $payment, $notification, $event),
            PaymentWebhookEventType::RefundSucceeded => throw new \LogicException('Refund results are applied on their own path.'),
        };
    }

    /**
     * Перечитывает строку уведомления под блокировкой уже применённой доставки.
     *
     * @param array{id: string, gateway_event_id: string} $candidate
     *
     * @return array{id: string, gateway_event_id: string, received_at: string}|PaymentApplication
     */
    private function lockNotification(array $candidate): array|PaymentApplication
    {
        $row = $this->inbox->lockForApplication($candidate['id']);
        if (null === $row) {
            throw PaymentApplicationRejected::invalidDocument();
        }
        if ('received' !== $row['processing_status']) {
            // Another worker committed this delivery while this one waited for
            // the event row: its result stands.
            return new PaymentApplication($row['gateway_event_id'], PaymentApplicationOutcome::Duplicate, 'claimed_by_another_worker');
        }
        if (null !== $row['result'] && str_starts_with($row['result'], 'deferred:')) {
            $deferral = mb_substr($row['result'], strlen('deferred:'));
            if (!in_array($deferral, self::reprocessableDeferrals(), true)) {
                // Строка ждёт правило другой задачи: её решение не подменяется.
                return new PaymentApplication($row['gateway_event_id'], PaymentApplicationOutcome::Deferred, $deferral);
            }
            // Строка ждала правила, которое эта задача уже умеет: обрабатываем как обычную.
        }

        return $row;
    }

    /**
     * Применяет результат возврата по его внешнему `refund.id`.
     *
     * Пока исполнитель возвратов не восстановил этот ID из сохранённого POST,
     * сопоставлять нечего: уведомление остаётся принятым и ждёт, а не подбирается
     * по платежу и сумме. Переход записывает {@see SettleRefund}, поэтому
     * исполнитель и этот шаг не расходятся.
     *
     * @param array{id: string, gateway_event_id: string, event_type: string, payment_id: ?string, gateway_payment_id: string, gateway_refund_id: ?string, raw_body_hex: string, received_at: string} $candidate
     */
    private function applyRefund(
        array $candidate,
        StoredGatewayNotification $notification,
        EntityManagerInterface $manager,
    ): PaymentApplication {
        $gatewayRefundId = $notification->gatewayObjectId;
        if (null === $candidate['gateway_refund_id'] || !hash_equals($candidate['gateway_refund_id'], $gatewayRefundId)) {
            throw PaymentApplicationRejected::storedEventMismatch();
        }

        $snapshot = $this->refundRows->byGatewayRefundId($gatewayRefundId);
        if (null === $snapshot) {
            return $this->deferred($candidate, self::DEFERRED_REFUND_ID_NOT_MAPPED);
        }

        // Результат возврата меняет только деньги и итог платежа, поэтому места и
        // мероприятие не блокируются. Порядок блокировок как при исполнении
        // возврата: платёж, затем возврат, затем принятое уведомление.
        $payment = $manager->find(Payment::class, $snapshot['payment_id']);
        if (!$payment instanceof Payment) {
            throw PaymentApplicationRejected::attemptNotFound();
        }
        $manager->refresh($payment, LockMode::PESSIMISTIC_WRITE);
        $refund = $manager->find(Refund::class, $snapshot['id']);
        if (!$refund instanceof Refund) {
            throw PaymentApplicationRejected::attemptNotFound();
        }
        $manager->refresh($refund, LockMode::PESSIMISTIC_WRITE);

        $row = $this->lockNotification($candidate);
        if ($row instanceof PaymentApplication) {
            return $row;
        }

        $now = (new SeatLedger($manager->getConnection(), $manager))->currentTime();
        $conflict = $this->refundDocumentConflict($payment, $refund, $notification);
        if (null !== $conflict) {
            // Документ противоречит сохранённой операции: успех не записывается, а
            // причина остаётся на разборе. Повторная доставка не меняет ничего.
            $payment->requireRefundFollowUp(SettleRefund::CONTRADICTION.': '.$conflict, $now);

            return $this->processed($row, 'refund_document_conflict_'.$conflict, PaymentApplicationOutcome::Ignored);
        }

        $this->inbox->associateAttempt($row['id'], $payment->getId());

        return match ($this->settleRefund->settle($payment, $refund, $gatewayRefundId, $now)) {
            RefundSettlement::Recorded => $this->processed($row, 'refund_succeeded_applied', PaymentApplicationOutcome::Applied),
            RefundSettlement::AlreadyRecorded => $this->processed($row, 'refund_already_succeeded', PaymentApplicationOutcome::Duplicate),
            RefundSettlement::Contradiction => $this->processed($row, SettleRefund::CONTRADICTION, PaymentApplicationOutcome::Ignored),
        };
    }

    /**
     * Перепроверяет под блокировкой, что уведомление описывает ту же операцию возврата:
     * внешний ID платежа, сумму и валюту. Расхождение — стабильная причина, а не деньги.
     */
    private function refundDocumentConflict(Payment $payment, Refund $refund, StoredGatewayNotification $notification): ?string
    {
        if ($refund->getPayment()->getId() !== $payment->getId()) {
            return 'refund_payment_mismatch';
        }
        $gatewayPaymentId = $payment->getGatewayPaymentId();
        if (null === $gatewayPaymentId || null === $notification->gatewayPaymentId
            || !hash_equals($gatewayPaymentId, $notification->gatewayPaymentId)
        ) {
            return 'refund_payment_id';
        }
        if ($refund->getAmountMinor() !== $notification->amountMinor) {
            return 'refund_amount';
        }
        if (!hash_equals($refund->getCurrency(), $notification->currency)
            || !hash_equals($payment->getCurrency(), $notification->currency)
        ) {
            return 'refund_currency';
        }

        return null;
    }

    /**
     * @param array{id: string, gateway_event_id: string, received_at: string}   $row
     * @param array{group_id: string, event_id: string}                          $context
     * @param array{started_at: \DateTimeImmutable, verified: list<string>}|null $competitorCheck
     */
    private function applySuccess(
        array $row,
        Payment $payment,
        StoredGatewayNotification $notification,
        LockedEvent $event,
        array $context,
        EntityManagerInterface $manager,
        SeatLedger $ledger,
        ?array $competitorCheck,
    ): PaymentApplication {
        $groupId = (string) $context['group_id'];
        $capturedAt = $notification->capturedAt ?? throw PaymentApplicationRejected::invalidDocument();
        $gatewayPaymentId = $notification->gatewayPaymentId ?? throw PaymentApplicationRejected::invalidDocument();
        $now = $event->now;
        $receivedAt = new \DateTimeImmutable($row['received_at']);

        if (null !== $payment->getCapturedAt() && !$payment->capturedAtIs($capturedAt)) {
            // Противоречащее время списания не усредняется, а остаётся на разбор.
            return $this->conflicted($row, $payment, $now);
        }

        $accounted = $this->payments->accountedPaymentId($groupId);
        if (null !== $accounted && $accounted !== $payment->getId()) {
            // Другое списание уже учтено: это избыточно и возвращается целиком.
            return $this->refundExcessPayment($row, $payment, $capturedAt, $receivedAt, $now, $gatewayPaymentId);
        }
        if (null !== $accounted) {
            return $this->processed($row, 'already_accounted', PaymentApplicationOutcome::Duplicate);
        }

        $choice = $this->chooseAccountedAttempt($this->payments->competingAttempts($groupId), $payment->getId(), $capturedAt);
        if ([] !== $choice['unsequenced'] || !$this->competitorsAreResolved($choice, $competitorCheck)) {
            return $this->deferred($row, self::DEFERRED_COMPETING_ATTEMPT);
        }
        if ($choice['id'] !== $payment->getId()) {
            return $this->deferred($row, self::DEFERRED_COMPETING_WINNER);
        }

        $group = $this->payments->group($groupId);
        if (null === $group) {
            throw PaymentApplicationRejected::groupNotFound();
        }
        $seats = $this->payments->attemptSeats($payment->getId());
        $this->verifiedSnapshot($seats, $payment, $groupId, $event->sourceId);

        $hasCancelledSeat = false;
        foreach ($seats as $seat) {
            if (RegistrationStatus::Cancelled->value === $seat['status']) {
                $hasCancelledSeat = true;
                break;
            }
        }
        if ((int) $group['payment_version'] !== $payment->getPaymentVersion() && !$hasCancelledSeat) {
            // Смена состава без отмены места — правило задачи 3.1.
            return $this->deferred($row, self::DEFERRED_COMPOSITION_CHANGED);
        }

        $this->refundOtherSuccesses($manager, $choice, $payment->getId());

        if ($capturedAt >= $event->startsAt) {
            return $this->refundWholePayment($row, $payment, $capturedAt, $receivedAt, $now, $gatewayPaymentId);
        }
        if ($capturedAt >= $payment->getHoldExpiresAt() && $now >= $event->startsAt) {
            return $this->refundReleasedSeats($row, $payment, $capturedAt, $receivedAt, $now, $seats, $gatewayPaymentId);
        }

        return $this->confirmOrRestore(
            $row,
            $payment,
            $event,
            $groupId,
            (string) $group['created_by'],
            $seats,
            $manager,
            $ledger,
            $capturedAt,
            $receivedAt,
            $now,
            $gatewayPaymentId,
        );
    }

    /**
     * Выбирает единственное фактически успешное списание группы: наименьшее время
     * списания, при равенстве — меньший номер попытки.
     *
     * `open` — попытки, списание которых ещё не исключено сверкой;
     * `unsequenced` — успехи без известного времени, которые нельзя упорядочить.
     *
     * @param list<array{id: string, attempt_number: int, status: string, captured_at: ?string}> $attempts
     *
     * @return array{id: string, captured_at: \DateTimeImmutable, successes: list<array{id: string, attempt_number: int, captured_at: \DateTimeImmutable}>, open: list<string>, unsequenced: list<string>}
     */
    private function chooseAccountedAttempt(array $attempts, string $currentId, \DateTimeImmutable $currentCapturedAt): array
    {
        $successes = [];
        $open = [];
        $unsequenced = [];
        foreach ($attempts as $attempt) {
            if ($attempt['id'] === $currentId) {
                $successes[] = [
                    'id' => $currentId,
                    'attempt_number' => $attempt['attempt_number'],
                    'captured_at' => $currentCapturedAt,
                ];
                continue;
            }
            if ('succeeded' === $attempt['status']) {
                if (null === $attempt['captured_at']) {
                    $unsequenced[] = $attempt['id'];
                    continue;
                }
                $successes[] = [
                    'id' => $attempt['id'],
                    'attempt_number' => $attempt['attempt_number'],
                    'captured_at' => new \DateTimeImmutable($attempt['captured_at']),
                ];
                continue;
            }
            if (self::outcomeIsOpen($attempt)) {
                $open[] = $attempt['id'];
            }
        }
        usort($successes, static fn (array $left, array $right): int => ($left['captured_at'] <=> $right['captured_at']) ?: ($left['attempt_number'] <=> $right['attempt_number']));
        $winner = $successes[0] ?? throw new \LogicException('The applied success is not part of its payment group.');

        return [
            'id' => $winner['id'],
            'captured_at' => $winner['captured_at'],
            'successes' => $successes,
            'open' => $open,
            'unsequenced' => $unsequenced,
        ];
    }

    /**
     * Доказывает ли сверка, что оставшиеся попытки не изменят выбор победителя.
     *
     * Ответ шлюза, полученный до конца миллисекунды победителя, ещё не исключает
     * списание конкурента в ту же миллисекунду: тогда решает номер попытки.
     *
     * @param array{open: list<string>, captured_at: \DateTimeImmutable}        $choice
     * @param array{started_at: \DateTimeImmutable, verified: list<string>}|null $competitorCheck
     */
    private function competitorsAreResolved(array $choice, ?array $competitorCheck): bool
    {
        if ([] === $choice['open']) {
            return true;
        }
        if (null === $competitorCheck || [] !== array_diff($choice['open'], $competitorCheck['verified'])) {
            return false;
        }

        return $competitorCheck['started_at'] >= self::millisecondEnd($choice['captured_at']);
    }

    /**
     * Исход попытки ещё не доказан: `created` не доказывает, что POST не ушёл,
     * `uncertain` — что не было commit, `pending` — что оплата не пришла позже.
     *
     * @param array{status: string} $attempt
     */
    private static function outcomeIsOpen(array $attempt): bool
    {
        return in_array($attempt['status'], ['created', 'uncertain', 'pending'], true);
    }

    /** Конец миллисекунды шлюза, в которую попало время списания. */
    private static function millisecondEnd(\DateTimeImmutable $capturedAt): \DateTimeImmutable
    {
        $utc = $capturedAt->setTimezone(new \DateTimeZone('UTC'));
        $microseconds = intdiv((int) $utc->format('u'), 1000) * 1000;

        return $utc
            ->setTime((int) $utc->format('H'), (int) $utc->format('i'), (int) $utc->format('s'))
            ->modify(sprintf('+%d microseconds', $microseconds + 1000));
    }

    /** @param array{id: string, gateway_event_id: string, received_at: string} $row */
    private function refundExcessPayment(
        array $row,
        Payment $payment,
        \DateTimeImmutable $capturedAt,
        \DateTimeImmutable $receivedAt,
        \DateTimeImmutable $now,
        string $gatewayPaymentId,
    ): PaymentApplication {
        $payment->applySignedSuccess($gatewayPaymentId, $capturedAt, $receivedAt, $now);
        $this->refunds->reserve(new RefundRequest(
            $payment->getId(),
            RefundReason::ExcessPayment,
            null,
            $payment->getAmountMinor(),
        ));

        return $this->processed($row, 'refund_reserved_excess_payment', PaymentApplicationOutcome::Applied);
    }

    /**
     * Возвращает целую сумму каждого другого успеха: возвраты его долей сложились
     * бы с полным возвратом и превысили списанное.
     *
     * @param array{successes: list<array{id: string, attempt_number: int, captured_at: \DateTimeImmutable}>} $choice
     */
    private function refundOtherSuccesses(EntityManagerInterface $manager, array $choice, string $accountedId): void
    {
        foreach ($choice['successes'] as $success) {
            if ($success['id'] === $accountedId) {
                continue;
            }
            $excess = $manager->find(Payment::class, $success['id']);
            if (!$excess instanceof Payment) {
                throw new \LogicException('The excess success of the payment group disappeared.');
            }
            $manager->refresh($excess, LockMode::PESSIMISTIC_WRITE);
            $this->refunds->reserve(new RefundRequest(
                $excess->getId(),
                RefundReason::ExcessPayment,
                null,
                $excess->getAmountMinor(),
            ));
        }
    }

    /** @param array{id: string, gateway_event_id: string, received_at: string} $row */
    private function refundWholePayment(
        array $row,
        Payment $payment,
        \DateTimeImmutable $capturedAt,
        \DateTimeImmutable $receivedAt,
        \DateTimeImmutable $now,
        string $gatewayPaymentId,
    ): PaymentApplication {
        $payment->applySignedSuccess($gatewayPaymentId, $capturedAt, $receivedAt, $now);
        $payment->markAccounted($now);
        $this->refunds->reserve(new RefundRequest(
            $payment->getId(),
            RefundReason::CaptureAfterStart,
            null,
            $payment->getAmountMinor(),
        ));

        return $this->processed($row, 'refund_reserved_capture_after_start', PaymentApplicationOutcome::Applied);
    }

    /**
     * @param array{id: string, gateway_event_id: string, received_at: string} $row
     * @param list<array{registration_id: string, status: string, snapshot_amount_minor: int}> $seats
     */
    private function refundReleasedSeats(
        array $row,
        Payment $payment,
        \DateTimeImmutable $capturedAt,
        \DateTimeImmutable $receivedAt,
        \DateTimeImmutable $now,
        array $seats,
        string $gatewayPaymentId,
    ): PaymentApplication {
        $payment->applySignedSuccess($gatewayPaymentId, $capturedAt, $receivedAt, $now);
        $payment->markAccounted($now);

        $cancelledShares = $this->reserveCancelledShareRefunds($payment, $seats, $capturedAt);
        $refunded = 0;
        foreach ($seats as $seat) {
            if (RegistrationStatus::Cancelled->value === $seat['status']) {
                continue;
            }
            $refunded += $this->reserveSeatRefund($payment, $seat);
        }

        $result = 'refund_reserved_'.$refunded.'_seats_after_start';

        return $this->processed($row, 0 === $cancelledShares ? $result : $result.'_and_'.$cancelledShares.'_cancelled_shares', PaymentApplicationOutcome::Applied);
    }

    /**
     * Сохраняет возврат доли каждого отменённого места.
     *
     * Списание после отмены возвращается целиком, списание не позднее отмены
     * решает общая политика по началу из снимка отмены.
     *
     * @param list<array{registration_id: string, status: string, snapshot_amount_minor: int}> $seats
     *
     * @return int число назначенных возвратов долей
     */
    private function reserveCancelledShareRefunds(Payment $payment, array $seats, \DateTimeImmutable $capturedAt): int
    {
        $cancelled = array_filter(
            $seats,
            static fn (array $seat): bool => RegistrationStatus::Cancelled->value === $seat['status'],
        );
        if ([] === $cancelled) {
            return 0;
        }

        $snapshots = [];
        foreach ($this->payments->cancellationSnapshots($payment->getId()) as $snapshot) {
            $snapshots[$snapshot['registration_id']] = $snapshot;
        }

        $reserved = 0;
        foreach ($cancelled as $seat) {
            $snapshot = $snapshots[$seat['registration_id']] ?? throw PaymentApplicationRejected::cancellationSnapshotMissing($seat['registration_id']);
            $cancelledAt = new \DateTimeImmutable($snapshot['cancelled_at']);
            $decision = $capturedAt > $cancelledAt
                ? CancellationRefundDecision::fullRefund($seat['snapshot_amount_minor'])
                : CancellationRefundPolicy::decide(
                    $capturedAt,
                    $cancelledAt,
                    new \DateTimeImmutable($snapshot['starts_at_at_cancellation']),
                    $seat['snapshot_amount_minor'],
                );
            if ($decision->refundAmountMinor <= 0) {
                continue;
            }
            $this->refunds->reserve(new RefundRequest(
                $payment->getId(),
                RefundReason::CancelledShare,
                $seat['registration_id'],
                $decision->refundAmountMinor,
            ));
            ++$reserved;
        }

        return $reserved;
    }

    /**
     * @param array{id: string, gateway_event_id: string, received_at: string} $row
     * @param list<array{registration_id: string, status: string, hold_expires_at: ?string, normalized_email: string, snapshot_amount_minor: int}> $seats
     */
    private function confirmOrRestore(
        array $row,
        Payment $payment,
        LockedEvent $event,
        string $groupId,
        string $authorId,
        array $seats,
        EntityManagerInterface $manager,
        SeatLedger $ledger,
        \DateTimeImmutable $capturedAt,
        \DateTimeImmutable $receivedAt,
        \DateTimeImmutable $now,
        string $gatewayPaymentId,
    ): PaymentApplication {
        $held = [];
        $released = [];
        foreach ($seats as $seat) {
            if (RegistrationStatus::Cancelled->value === $seat['status']) {
                continue;
            }
            $occupies = RegistrationStatus::Confirmed->value === $seat['status']
                || (RegistrationStatus::PendingPayment->value === $seat['status'] && $this->holdIsActive($seat['hold_expires_at'], $now));
            if ($occupies) {
                $held[] = $seat;
            } else {
                $released[] = $seat;
            }
        }

        if ([] !== $held && [] !== $released) {
            // Снимок исходных сроков противоречив: часть группы держит резерв, часть уже освобождена.
            return $this->conflicted($row, $payment, $now, 'hold_snapshot_conflict');
        }

        $representative = $this->payments->representativeEmail($groupId);
        if (null === $representative) {
            throw PaymentApplicationRejected::representativeUnknown();
        }
        $restorable = [] === $released || $this->releasedSeatsFit($event, $authorId, $released, $ledger, $now);

        if ($restorable && [] !== $released) {
            // Устаревшая бронь занимает частичный уникальный индекс: освобождаем
            // его до повторного занятия email.
            $ledger->expireStaleHolds($event->sourceId, $now);
            $manager->flush();
        }

        $payment->applySignedSuccess($gatewayPaymentId, $capturedAt, $receivedAt, $now);
        $payment->markAccounted($now);

        $refunded = 0;
        if (!$restorable) {
            foreach ($released as $seat) {
                $refunded += $this->reserveSeatRefund($payment, $seat);
            }
        }
        $cancelledShares = $this->reserveCancelledShareRefunds($payment, $seats, $capturedAt);

        $payload = [
            'group_id' => $groupId,
            'event_id' => $event->sourceId,
            'event_title' => $event->title,
            'starts_at' => $event->startsAt->format(\DateTimeInterface::ATOM),
            'timezone' => $event->timezone,
        ];
        $confirmed = [];
        foreach ($restorable ? [...$held, ...$released] : [] as $seatRow) {
            $seat = $manager->find(Registration::class, $seatRow['registration_id']);
            if (!$seat instanceof Registration) {
                throw PaymentApplicationRejected::groupNotFound();
            }
            $manager->refresh($seat);
            $from = $seat->getStatus();
            if (RegistrationStatus::Confirmed !== $from) {
                if (RegistrationStatus::PendingPayment === $from) {
                    $seat->confirm($now);
                } else {
                    $seat->restoreAfterLateCapture($now);
                }
                $ledger->save(new RegistrationHistory(
                    $ledger->newId(),
                    $seat,
                    $from,
                    RegistrationStatus::Confirmed,
                    null,
                    $now,
                ));
            }
            $this->emails->enqueue(
                'registration:'.$seat->getId().':confirmed',
                $seat->getParticipantEmailSnapshot(),
                'registration_confirmed',
                [...$payload, 'registration_id' => $seat->getId(), 'participant_name' => $seat->getParticipantNameSnapshot()],
            );
            $confirmed[] = $seat->getParticipantNameSnapshot();
        }
        if ([] !== $confirmed) {
            $this->emails->enqueue(
                'registration-group:'.$groupId.':summary',
                $representative,
                'registration_group_summary',
                [...$payload, 'participant_names' => $confirmed],
            );
        }

        $result = match (true) {
            [] !== $released && !$restorable => 'refund_reserved_'.$refunded.'_seats',
            [] !== $released => 'restored_'.count($confirmed).'_seats',
            [] === $confirmed => 'no_seats_confirmed',
            default => 'confirmed_'.count($confirmed).'_seats',
        };
        if (0 < $cancelledShares) {
            $result .= '_and_'.$cancelledShares.'_cancelled_shares';
        }

        return $this->processed($row, $result, PaymentApplicationOutcome::Applied);
    }

    /**
     * @param list<array{registration_id: string, normalized_email: string, snapshot_amount_minor: int}> $released
     */
    private function releasedSeatsFit(
        LockedEvent $event,
        string $authorId,
        array $released,
        SeatLedger $ledger,
        \DateTimeImmutable $now,
    ): bool {
        if ([] === $released) {
            return true;
        }
        $requested = count($released);
        if ($requested > $event->availableSeats($ledger->occupiedAt($event->sourceId, $now))) {
            return false;
        }
        $emails = array_map(static fn (array $seat): string => $seat['normalized_email'], $released);
        if ([] !== $ledger->emailsHoldingSeats($event->sourceId, $emails, $now)) {
            return false;
        }

        return $requested <= (new RepresentativeLimit($ledger))->remaining($event->sourceId, $authorId, $now);
    }

    /**
     * @param array{registration_id: string, snapshot_amount_minor: int} $seat
     */
    private function reserveSeatRefund(Payment $payment, array $seat): int
    {
        if ($seat['snapshot_amount_minor'] <= 0) {
            return 0;
        }
        $this->refunds->reserve(new RefundRequest(
            $payment->getId(),
            RefundReason::LateCaptureUnrestored,
            $seat['registration_id'],
            $seat['snapshot_amount_minor'],
        ));

        return 1;
    }

    /** Причины, которые эта задача уже умеет разрешать; чужие deferral не подхватываются. */
    private static function reprocessableDeferrals(): array
    {
        return [
            self::DEFERRED_LATE_CAPTURE,
            self::DEFERRED_EXPIRED_HOLD,
            self::DEFERRED_RELEASED_SEAT,
            self::DEFERRED_REFUND_ID_NOT_MAPPED,
            // Строки, отложенные до 3.2, ждут того же исхода и переоцениваются.
            self::DEFERRED_COMPETING_ATTEMPT,
            self::DEFERRED_COMPETING_WINNER,
            // Строки, принятые до 2.7, ждали эту же задачу: они переоцениваются
            // и остаются ожиданием сопоставления, пока внешнего ID нет.
            self::LEGACY_DEFERRED_REFUND,
        ];
    }

    /**
     * Closes the attempt of a signed refusal without touching the reservation.
     *
     * The original hold and the seats stay exactly as they are, so a deliberate
     * new attempt may start while that hold is live, while a replay of the
     * original client key still resolves to this attempt. A captured or counted
     * success is never downgraded by a late refusal.
     *
     * @param array{id: string, gateway_event_id: string, received_at: string} $row
     */
    private function applyCanceled(
        array $row,
        Payment $payment,
        StoredGatewayNotification $notification,
        LockedEvent $event,
    ): PaymentApplication {
        if (PaymentStatus::Succeeded === $payment->getStatus() || null !== $payment->getAccountedAt()) {
            return $this->processed($row, 'succeeded_payment_not_downgraded', PaymentApplicationOutcome::Ignored);
        }
        if (in_array($payment->getStatus(), [PaymentStatus::Failed, PaymentStatus::Expired], true)) {
            // The attempt is already closed; a repeated refusal is diagnosed as
            // such instead of being reported as a new transition.
            return $this->processed($row, 'attempt_already_canceled', PaymentApplicationOutcome::Ignored);
        }

        $payment->applySignedDecline(
            $notification->gatewayPaymentId,
            'gateway_canceled',
            'The gateway canceled this payment.',
            new \DateTimeImmutable($row['received_at']),
            $event->now,
        );

        return $this->processed($row, 'offer_released', PaymentApplicationOutcome::Applied);
    }

    /**
     * Proves the stored seat snapshot still describes this group and attempt.
     *
     * The immutable per-seat prices, the seat rows, their membership and the
     * attempt total are several stored facts; a disagreement — or a seat that
     * belongs to another group or event — means the snapshot cannot be trusted
     * and nothing is confirmed or accounted.
     *
     * @param list<array{registration_id: string, group_id: string, event_id: string, status: string, hold_expires_at: ?string, seat_amount_minor: int, seat_currency: ?string, snapshot_amount_minor: int}> $seats
     */
    private function verifiedSnapshot(array $seats, Payment $payment, string $groupId, string $eventId): void
    {
        $total = 0;
        foreach ($seats as $seat) {
            if ($seat['group_id'] !== $groupId
                || $seat['event_id'] !== $eventId
                || $seat['seat_amount_minor'] !== $seat['snapshot_amount_minor']
                || $seat['seat_currency'] !== $payment->getCurrency()
            ) {
                throw PaymentApplicationRejected::seatSnapshotMismatch();
            }
            if ($total > PHP_INT_MAX - $seat['snapshot_amount_minor']) {
                throw PaymentApplicationRejected::seatSnapshotMismatch();
            }
            $total += $seat['snapshot_amount_minor'];
        }
        if ($total !== $payment->getAmountMinor()) {
            throw PaymentApplicationRejected::seatSnapshotMismatch();
        }
    }

    /**
     * Whether a stored deadline still holds the reservation at processing time.
     *
     * The moment is the database instant taken under the event row lock, so an
     * expired hold is recognised even when nothing changed the stored status.
     */
    private function holdIsActive(?string $holdExpiresAt, \DateTimeImmutable $now): bool
    {
        return null !== $holdExpiresAt && new \DateTimeImmutable($holdExpiresAt) > $now;
    }

    /**
     * Keeps a contradicting capture instant as a review, not as money.
     *
     * The stored instant of one gateway payment is not rewritten and the group's
     * accounted success, seats, history and letters stay exactly as committed. A
     * review reason is the diagnosable trail; it is set once and later work may
     * resolve it.
     *
     * @param array{id: string, gateway_event_id: string, received_at: string} $row
     */
    private function conflicted(array $row, Payment $payment, \DateTimeImmutable $now, string $reason = 'captured_at_conflict'): PaymentApplication
    {
        $payment->openReview($reason, $now);

        return $this->processed($row, $reason, PaymentApplicationOutcome::Ignored);
    }

    /**
     * Proves the signed document still describes the locked attempt.
     *
     * This is the same identity, amount and currency comparison the inbox made
     * when it accepted the delivery, repeated against the locked rows because
     * the attempt may have changed since (or the notification may have arrived
     * before the creation answer). A disagreement is refused instead of applied.
     *
     * @param array{group_id: string, event_id: string} $context
     */
    private function verifyAgainstLockedAttempt(Payment $payment, array $context, StoredGatewayNotification $notification): void
    {
        if ($notification->attemptId !== $payment->getId()) {
            throw PaymentApplicationRejected::attemptMismatch('payment_attempt_id');
        }
        if ($notification->orderId !== (string) $context['group_id'] || $payment->getGroup()->getId() !== (string) $context['group_id']) {
            throw PaymentApplicationRejected::attemptMismatch('order_id');
        }
        if ($notification->paymentVersion !== $payment->getPaymentVersion()) {
            throw PaymentApplicationRejected::attemptMismatch('payment_version');
        }
        $gatewayPaymentId = $notification->gatewayPaymentId;
        if (null === $gatewayPaymentId) {
            throw PaymentApplicationRejected::attemptMismatch('gateway_payment_id');
        }
        $knownGatewayId = $payment->getGatewayPaymentId();
        if (null !== $knownGatewayId && !hash_equals($knownGatewayId, $gatewayPaymentId)) {
            throw PaymentApplicationRejected::attemptMismatch('gateway_payment_id');
        }
        if (!hash_equals($payment->getCurrency(), $notification->currency)) {
            throw PaymentApplicationRejected::attemptMismatch('currency');
        }
        if ($payment->getAmountMinor() !== $notification->amountMinor) {
            throw PaymentApplicationRejected::attemptMismatch('amount');
        }
    }

    /** Parses the accepted bytes with the same document DTO and parsers as ingest. */
    private function readSignedDocument(string $rawBodyHex): StoredGatewayNotification
    {
        $body = hex2bin($rawBodyHex);
        if (false === $body) {
            throw PaymentApplicationRejected::invalidDocument();
        }
        try {
            $document = $this->serializer->deserialize($body, GatewayNotificationInputDTO::class, 'json', [
                JsonDecode::ASSOCIATIVE => false,
            ]);
        } catch (\Throwable) {
            throw PaymentApplicationRejected::invalidDocument();
        }
        if (!$document instanceof GatewayNotificationInputDTO || 0 !== count($this->validator->validate($document))) {
            throw PaymentApplicationRejected::invalidDocument();
        }

        return StoredGatewayNotification::fromDto($document);
    }

    /** @param array{id: string, gateway_event_id: string} $row */
    private function processed(array $row, string $result, PaymentApplicationOutcome $outcome): PaymentApplication
    {
        $this->inbox->markProcessed($row['id'], $result);

        return new PaymentApplication($row['gateway_event_id'], $outcome, $result);
    }

    /** @param array{id: string, gateway_event_id: string} $row */
    private function deferred(array $row, string $reason): PaymentApplication
    {
        $this->inbox->markDeferred($row['id'], $reason);

        return new PaymentApplication($row['gateway_event_id'], PaymentApplicationOutcome::Deferred, $reason);
    }

    /**
     * Records a refused application after its transaction was rolled back.
     *
     * Only a stable reason reaches the inbox: a deliberate refusal exposes its
     * code, any other error only its class. Statement values, the signed body and
     * the signature are never written, and the row keeps its accepted state when
     * even this short update cannot be executed.
     *
     * @param array{id: string, gateway_event_id: string, event_type: string, payment_id: ?string, gateway_payment_id: string, gateway_refund_id: ?string, raw_body_hex: string, received_at: string} $candidate
     */
    private function recordFailure(array $candidate, \Throwable $error): PaymentApplication
    {
        $reason = $error instanceof PaymentApplicationRejected ? $error->reason : get_debug_type($error);
        try {
            $this->inbox->markFailed($candidate['id'], $reason);
        } catch (\Throwable) {
            // The reported reason stays the original one; the accepted row is
            // kept and can be retried or diagnosed later.
        }

        return new PaymentApplication($candidate['gateway_event_id'], PaymentApplicationOutcome::Failed, $reason);
    }

    private function manager(): EntityManagerInterface
    {
        $manager = $this->registry->getManager();
        if (!$manager instanceof EntityManagerInterface) {
            throw new \LogicException('The payment application requires the ORM entity manager.');
        }

        return $manager;
    }
}
