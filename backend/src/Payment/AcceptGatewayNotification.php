<?php

declare(strict_types=1);

namespace App\Payment;

use App\Payment\DTO\Input\GatewayNotificationInputDTO;
use App\Payment\DTO\Input\GatewayNotificationObjectInputDTO;
use App\Payment\DTO\Output\GatewayNotificationOutputDTO;
use App\Payment\Integration\Gateway\GatewayAmount;
use App\Payment\Integration\Gateway\GatewayInstant;
use App\Payment\Integration\Gateway\GatewayProtocolViolation;
use App\Payment\Repository\PaymentWebhookInbox;

/**
 * Accepts one authenticated gateway notification into the durable inbox.
 *
 * The signature was already verified over the exact request bytes, so this step
 * only decides whether the signed document is a known event about a known
 * attempt and whether it can be stored as is. Nothing is applied here: seat
 * confirmation, the single accounted success, refund creation and background
 * recovery belong to later tasks, and a 2xx answer therefore means "stored",
 * never "paid".
 *
 * A rejected delivery writes nothing at all, so an invalid or contradictory
 * notification cannot change a payment, a seat or an accepted inbox row.
 */
final readonly class AcceptGatewayNotification
{
    public function __construct(private PaymentWebhookInbox $inbox)
    {
    }

    public function accept(
        GatewayNotificationInputDTO $notification,
        string $rawBody,
        string $signedEventId,
    ): GatewayNotificationOutputDTO {
        // The unsigned header must repeat the signed body id, otherwise the
        // delivery is about two different notifications.
        if ('' === $signedEventId || !hash_equals($signedEventId, $notification->id)) {
            throw GatewayNotificationRejected::conflict(GatewayNotificationRejected::EVENT_ID_MISMATCH);
        }

        $eventType = $notification->eventType();
        // A repeat is answered from the accepted row: the same bytes acknowledge
        // the original work, other bytes are a diagnosable conflict. Neither path
        // re-reads the attempt or writes anything.
        $existing = $this->inbox->existing($notification->id, $rawBody);
        if (PaymentWebhookReceipt::Duplicate === $existing) {
            return new GatewayNotificationOutputDTO('accepted', $notification->id, true);
        }
        if (PaymentWebhookReceipt::Conflict === $existing) {
            throw GatewayNotificationRejected::conflict(GatewayNotificationRejected::EVENT_BODY_CONFLICT);
        }

        $verified = $this->verify($eventType, $notification);
        $receipt = $this->inbox->store(
            $eventType,
            $notification->id,
            $verified['gatewayPaymentId'],
            $verified['gatewayRefundId'],
            $rawBody,
            $verified['paymentId'],
        );

        return match ($receipt) {
            PaymentWebhookReceipt::Stored => new GatewayNotificationOutputDTO('accepted', $notification->id, false),
            PaymentWebhookReceipt::Duplicate => new GatewayNotificationOutputDTO('accepted', $notification->id, true),
            PaymentWebhookReceipt::Conflict => throw GatewayNotificationRejected::conflict(
                GatewayNotificationRejected::EVENT_BODY_CONFLICT,
            ),
        };
    }

    /**
     * Checks the signed document against the event type and the stored attempt.
     *
     * @return array{gatewayPaymentId: string, gatewayRefundId: ?string, paymentId: ?string}
     */
    private function verify(PaymentWebhookEventType $eventType, GatewayNotificationInputDTO $notification): array
    {
        $object = $notification->object;
        $amountMinor = $this->amountMinor($object->amount->value);
        $this->assertStatus($eventType, $object);

        return PaymentWebhookEventType::RefundSucceeded === $eventType
            ? $this->verifiedRefund($object, $amountMinor)
            : $this->verifiedPayment($object, $amountMinor);
    }

    /**
     * The event name and the object status must describe the same fact, and a
     * captured payment must carry the absolute instant that later rules use.
     */
    private function assertStatus(PaymentWebhookEventType $eventType, GatewayNotificationObjectInputDTO $object): void
    {
        $expectedStatus = PaymentWebhookEventType::PaymentCanceled === $eventType ? 'canceled' : 'succeeded';
        if ($expectedStatus !== $object->status) {
            throw GatewayNotificationRejected::conflict(GatewayNotificationRejected::EVENT_STATUS_MISMATCH);
        }
        if (PaymentWebhookEventType::PaymentSucceeded === $eventType && null === $object->capturedAt) {
            throw GatewayNotificationRejected::invalidDocument();
        }
        if (null !== $object->capturedAt) {
            try {
                // The same parser the creation answer uses; the exact instant is
                // kept in the stored bytes for later application.
                GatewayInstant::parse($object->capturedAt);
            } catch (GatewayProtocolViolation) {
                throw GatewayNotificationRejected::invalidDocument();
            }
        }
    }

    /**
     * A payment notification is located by the metadata EventHub itself sent.
     *
     * That is the only way to find the attempt when the signed notification
     * arrives before the creation answer stored the external payment id, so a
     * missing gateway id on the attempt is expected and not an error. A
     * different known gateway id contradicts the stored attempt.
     *
     * @return array{gatewayPaymentId: string, gatewayRefundId: null, paymentId: string}
     */
    private function verifiedPayment(GatewayNotificationObjectInputDTO $object, int $amountMinor): array
    {
        $metadata = $object->metadata;
        if (null === $metadata
            || null === $metadata->orderId
            || null === $metadata->paymentAttemptId
            || null === $metadata->paymentVersion
        ) {
            throw GatewayNotificationRejected::conflict(GatewayNotificationRejected::ATTEMPT_METADATA_MISMATCH);
        }
        $attempt = $this->inbox->attempt($metadata->paymentAttemptId);
        if (null === $attempt
            || !hash_equals($attempt['group_id'], $metadata->orderId)
            || $attempt['payment_version'] !== (int) $metadata->paymentVersion
        ) {
            throw GatewayNotificationRejected::conflict(GatewayNotificationRejected::ATTEMPT_METADATA_MISMATCH);
        }
        if ($attempt['amount_minor'] !== $amountMinor) {
            throw GatewayNotificationRejected::conflict(GatewayNotificationRejected::AMOUNT_MISMATCH);
        }
        if (!hash_equals($attempt['currency'], $object->amount->currency)) {
            throw GatewayNotificationRejected::conflict(GatewayNotificationRejected::CURRENCY_MISMATCH);
        }
        if (null !== $attempt['gateway_payment_id'] && !hash_equals($attempt['gateway_payment_id'], $object->id)) {
            throw GatewayNotificationRejected::conflict(GatewayNotificationRejected::GATEWAY_PAYMENT_MISMATCH);
        }

        return ['gatewayPaymentId' => $object->id, 'gatewayRefundId' => null, 'paymentId' => $attempt['id']];
    }

    /**
     * A refund notification is kept by its exact external refund id.
     *
     * A local Refund does not exist yet, so the amount is not matched against a
     * refund intent: only a known payment attempt bounds it. A refund whose
     * payment is not linked locally yet is still stored, without a payment
     * association, so a later step can match it instead of it being dropped.
     *
     * @return array{gatewayPaymentId: string, gatewayRefundId: string, paymentId: ?string}
     */
    private function verifiedRefund(GatewayNotificationObjectInputDTO $object, int $amountMinor): array
    {
        if (null === $object->paymentId) {
            throw GatewayNotificationRejected::invalidDocument();
        }
        $attempt = $this->inbox->attemptByGatewayPaymentId($object->paymentId);
        if (null === $attempt) {
            return ['gatewayPaymentId' => $object->paymentId, 'gatewayRefundId' => $object->id, 'paymentId' => null];
        }
        if (!hash_equals($attempt['currency'], $object->amount->currency)) {
            throw GatewayNotificationRejected::conflict(GatewayNotificationRejected::CURRENCY_MISMATCH);
        }
        if ($amountMinor > $attempt['amount_minor']) {
            throw GatewayNotificationRejected::conflict(GatewayNotificationRejected::AMOUNT_MISMATCH);
        }

        return ['gatewayPaymentId' => $object->paymentId, 'gatewayRefundId' => $object->id, 'paymentId' => $attempt['id']];
    }

    private function amountMinor(string $value): int
    {
        try {
            $amountMinor = GatewayAmount::minor($value);
        } catch (GatewayProtocolViolation) {
            throw GatewayNotificationRejected::invalidDocument();
        }
        if ($amountMinor <= 0) {
            // The gateway itself refuses to create a payment or a refund for a
            // non-positive amount, so such a document is invalid whatever it
            // refers to; without this check an unknown refund would be stored.
            throw GatewayNotificationRejected::invalidDocument();
        }

        return $amountMinor;
    }
}
