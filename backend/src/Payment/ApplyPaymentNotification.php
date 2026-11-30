<?php

declare(strict_types=1);

namespace App\Payment;

use App\Notification\EmailQueue;
use App\Payment\DTO\Input\GatewayNotificationInputDTO;
use App\Payment\Entity\Payment;
use App\Payment\Repository\PaymentRepository;
use App\Payment\Repository\PaymentWebhookInbox;
use App\Registration\Entity\Registration;
use App\Registration\Entity\RegistrationHistory;
use App\Registration\LockedEvent;
use App\Registration\RegistrationStatus;
use App\Registration\Repository\SeatLedger;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Component\Serializer\Encoder\JsonDecode;
use Symfony\Component\Serializer\SerializerInterface;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * Applies one accepted signed notification to an active paid reservation.
 *
 * The accepted inbox row is the only input: a browser return, an unsigned
 * creation answer or a stored `pending` status never confirms anything. One
 * answer is applied per call, and the whole transition is one database
 * transaction under the same event row lock registration, import, cancellation
 * and payment creation already use. Locks are always taken in the same order —
 * event row, then payment attempt, then notification — so no path can invert the
 * order and two workers cannot interleave a money and a seat transition.
 *
 * Inside that transaction the attempt, its immutable seat snapshot, the group
 * composition version, the group's and every seat's original deadline and the
 * group's accounted success are re-read and revalidated against the signed bytes
 * before anything is written. A repeated success therefore finds the same
 * accounted attempt and adds nothing, an outdated refusal cannot undo a captured
 * success, and a valid capture of a reservation that is still active right now
 * confirms seats that were already held — no new occupancy, no new hold and no
 * second email slot is taken.
 *
 * Work owned by a later task stays pending instead of being guessed: a capture
 * outside the original hold or after the start, a reservation whose group or
 * seat deadline has already passed by the processing instant, a changed paid
 * composition, a seat that was already released and every refund result are kept
 * durable in the inbox for the late-capture, composition, refund and
 * competing-payment rules. A timely capture remains valid evidence even when its
 * delivery arrives after the hold, but it is revalidated under 2.1 before any
 * seat is confirmed. A refund result touches nothing but its own inbox row, so it
 * takes no event or payment lock and cannot invert that order. Nothing here calls
 * the gateway or SMTP, so no external system is involved in this transaction.
 */
final class ApplyPaymentNotification
{
    /** More than one attempt of the group could have charged the payer. */
    public const string DEFERRED_COMPETING_ATTEMPT = 'competing_attempt_requires_task_3_2';

    /** The capture happened after the original hold or after the event started. */
    public const string DEFERRED_LATE_CAPTURE = 'late_capture_requires_task_2_1';

    /** The group or a seat is no longer held at processing time. */
    public const string DEFERRED_EXPIRED_HOLD = 'hold_expired_requires_task_2_1';

    /** A seat of the attempt is no longer reserved, so restoration rules apply. */
    public const string DEFERRED_RELEASED_SEAT = 'released_seat_requires_task_2_1';

    /** The paid composition of the group changed after this attempt was offered. */
    public const string DEFERRED_COMPOSITION_CHANGED = 'composition_changed_requires_task_3_1';

    /** Refund results are applied by the refund task, not here. */
    public const string DEFERRED_REFUND = 'refund_application_requires_task_2_7';

    public function __construct(
        private readonly ManagerRegistry $registry,
        private readonly PaymentRepository $payments,
        private readonly PaymentWebhookInbox $inbox,
        private readonly EmailQueue $emails,
        private readonly SerializerInterface $serializer,
        private readonly ValidatorInterface $validator,
    ) {
    }

    /**
     * Applies the next eligible accepted notification, or reports that none is
     * waiting. The caller decides how often to repeat this bounded step.
     */
    public function applyNext(): ?PaymentApplication
    {
        $candidate = $this->inbox->nextPending();
        if (null === $candidate) {
            return null;
        }

        $manager = $this->manager();
        $connection = $manager->getConnection();
        $connection->beginTransaction();

        try {
            $application = $this->apply($candidate, $manager);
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
     * @param array{id: string, gateway_event_id: string, event_type: string, payment_id: ?string, gateway_payment_id: string, gateway_refund_id: ?string, raw_body_hex: string, received_at: string} $candidate
     */
    private function apply(array $candidate, EntityManagerInterface $manager): PaymentApplication
    {
        $notification = $this->readSignedDocument($candidate['raw_body_hex']);
        $storedEventType = PaymentWebhookEventType::tryFrom($candidate['event_type']);
        if (null === $storedEventType || $storedEventType !== $notification->eventType) {
            throw PaymentApplicationRejected::storedEventMismatch();
        }

        if (PaymentWebhookEventType::RefundSucceeded === $notification->eventType) {
            // A refund result is applied by the refund task; here it is only kept
            // as accepted and named pending, so it is neither lost nor reported
            // as a completed refund.
            return $this->deferred($candidate, self::DEFERRED_REFUND);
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
            return new PaymentApplication($row['gateway_event_id'], PaymentApplicationOutcome::Deferred, mb_substr($row['result'], strlen('deferred:')));
        }

        $this->verifyAgainstLockedAttempt($payment, $context, $notification);
        $this->inbox->associateAttempt($row['id'], $payment->getId());

        return match ($notification->eventType) {
            PaymentWebhookEventType::PaymentSucceeded => $this->applySuccess($row, $payment, $notification, $event, $context, $manager, $ledger),
            PaymentWebhookEventType::PaymentCanceled => $this->applyCanceled($row, $payment, $notification, $event),
            PaymentWebhookEventType::RefundSucceeded => throw new \LogicException('Refund results are deferred before this point.'),
        };
    }

    /**
     * Confirms the already reserved seats of one accounted success.
     *
     * Every check runs before any write: the group may not already count another
     * success, no other attempt may still charge, the stored capture instant may
     * not contradict this report, the capture must precede both the original hold
     * deadline and the start, the group's paid composition and hold must still be
     * the ones this attempt was offered for, and every snapshot seat must belong
     * to this group and event, still be pending with its saved price and currency
     * and still have a live deadline at the processing instant. Only then does the
     * payment become the single accounted success, each seat is confirmed with its
     * history entry and the existing registration letters are queued once.
     *
     * @param array{id: string, gateway_event_id: string, received_at: string} $row
     * @param array{group_id: string, event_id: string}                     $context
     */
    private function applySuccess(
        array $row,
        Payment $payment,
        StoredGatewayNotification $notification,
        LockedEvent $event,
        array $context,
        EntityManagerInterface $manager,
        SeatLedger $ledger,
    ): PaymentApplication {
        $groupId = (string) $context['group_id'];
        $capturedAt = $notification->capturedAt ?? throw PaymentApplicationRejected::invalidDocument();
        $now = $event->now;

        $accounted = $this->payments->accountedPaymentId($groupId);
        if (null !== $accounted && $accounted !== $payment->getId()) {
            return $this->deferred($row, self::DEFERRED_COMPETING_ATTEMPT);
        }
        if (null !== $payment->getCapturedAt() && !$payment->capturedAtIs($capturedAt)) {
            // The stored capture of this gateway payment is a fact, not a value
            // to average: a contradicting report changes no money, seat or
            // letter and leaves a review trail instead.
            return $this->conflicted($row, $payment, $now);
        }
        if (null !== $accounted) {
            return $this->processed($row, 'already_accounted', PaymentApplicationOutcome::Duplicate);
        }
        if ($this->payments->anotherAttemptMayHaveCharged($groupId, $payment->getId())) {
            // Choosing the single counted charge between attempts is a later
            // decision; until then this success is kept, not applied.
            return $this->deferred($row, self::DEFERRED_COMPETING_ATTEMPT);
        }
        // The capture instant decides, not the moment this delivery is
        // processed: a timely capture stays valid when its notification arrives
        // later. Restoration after the hold or after the start follows 2.1.
        if ($capturedAt >= $payment->getHoldExpiresAt() || $capturedAt >= $event->startsAt) {
            return $this->deferred($row, self::DEFERRED_LATE_CAPTURE);
        }

        // This path confirms a reservation that is still active right now. The
        // group, its paid composition and every seat are re-read under the event
        // lock: a hold that has already passed is released even when no worker
        // changed the stored status, and confirming it here would need the
        // restoration rules (capacity, email, limit) of task 2.1.
        $group = $this->payments->group($groupId);
        if (null === $group) {
            throw PaymentApplicationRejected::groupNotFound();
        }
        if ((int) $group['payment_version'] !== $payment->getPaymentVersion()) {
            return $this->deferred($row, self::DEFERRED_COMPOSITION_CHANGED);
        }
        if (!$this->holdIsActive($group['hold_expires_at'], $now)) {
            return $this->deferred($row, self::DEFERRED_EXPIRED_HOLD);
        }

        $seats = $this->payments->attemptSeats($payment->getId());
        $this->verifiedSnapshot($seats, $payment, $groupId, $event->sourceId);
        foreach ($seats as $seat) {
            if (RegistrationStatus::PendingPayment->value !== $seat['status']) {
                // A cancelled or released seat is never confirmed or restored here.
                return $this->deferred($row, self::DEFERRED_RELEASED_SEAT);
            }
            if (!$this->holdIsActive($seat['hold_expires_at'], $now)) {
                return $this->deferred($row, self::DEFERRED_EXPIRED_HOLD);
            }
        }

        $representative = $this->payments->representativeEmail($groupId);
        if (null === $representative) {
            throw PaymentApplicationRejected::representativeUnknown();
        }

        $receivedAt = new \DateTimeImmutable($row['received_at']);
        $payment->applySignedSuccess($notification->gatewayPaymentId, $capturedAt, $receivedAt, $now);
        $payment->markAccounted($now);

        $payload = [
            'group_id' => $groupId,
            'event_id' => $event->sourceId,
            'event_title' => $event->title,
            'starts_at' => $event->startsAt->format(\DateTimeInterface::ATOM),
            'timezone' => $event->timezone,
        ];
        $confirmed = [];
        foreach ($seats as $seatRow) {
            $seat = $manager->find(Registration::class, $seatRow['registration_id']);
            if (!$seat instanceof Registration) {
                throw PaymentApplicationRejected::groupNotFound();
            }
            $manager->refresh($seat);
            $seat->confirm($now);
            $ledger->save(new RegistrationHistory(
                $ledger->newId(),
                $seat,
                RegistrationStatus::PendingPayment,
                RegistrationStatus::Confirmed,
                null,
                $now,
            ));
            // The same durable queue, template and business key the free
            // registration path uses, so a repeat cannot queue a second letter.
            $this->emails->enqueue(
                'registration:'.$seat->getId().':confirmed',
                $seat->getParticipantEmailSnapshot(),
                'registration_confirmed',
                [...$payload, 'registration_id' => $seat->getId(), 'participant_name' => $seat->getParticipantNameSnapshot()],
            );
            $confirmed[] = $seat->getParticipantNameSnapshot();
        }
        $this->emails->enqueue(
            'registration-group:'.$groupId.':summary',
            $representative,
            'registration_group_summary',
            [...$payload, 'participant_names' => $confirmed],
        );

        $result = 'confirmed_'.count($confirmed).'_seats';

        return $this->processed($row, $result, PaymentApplicationOutcome::Applied);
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
    private function conflicted(array $row, Payment $payment, \DateTimeImmutable $now): PaymentApplication
    {
        $payment->openReview('captured_at_conflict', $now);

        return $this->processed($row, 'captured_at_conflict', PaymentApplicationOutcome::Ignored);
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
