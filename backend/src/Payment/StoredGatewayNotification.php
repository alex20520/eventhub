<?php

declare(strict_types=1);

namespace App\Payment;

use App\Payment\DTO\Input\GatewayNotificationInputDTO;
use App\Payment\Integration\Gateway\GatewayAmount;
use App\Payment\Integration\Gateway\GatewayInstant;
use App\Payment\Integration\Gateway\GatewayProtocolViolation;

/**
 * The facts of one stored signed notification, parsed with the ingest parsers.
 *
 * The durable inbox keeps the signed bytes exactly as they were accepted. This
 * object reads them again for the application step with the same document DTO,
 * the same amount parser and the same instant parser the ingest used, so there
 * is no second money or timestamp policy and no float or second of precision is
 * lost on the way. Applying the result still revalidates these facts against the
 * locked attempt, because the accepted document is evidence about the gateway,
 * not about local state.
 */
final readonly class StoredGatewayNotification
{
    private function __construct(
        public PaymentWebhookEventType $eventType,
        public string $gatewayObjectId,
        public ?string $gatewayPaymentId,
        public int $amountMinor,
        public string $currency,
        public ?\DateTimeImmutable $capturedAt,
        public ?string $attemptId,
        public ?string $orderId,
        public ?int $paymentVersion,
    ) {
    }

    /**
     * @throws PaymentApplicationRejected when the stored bytes are not a usable document
     */
    public static function fromDto(GatewayNotificationInputDTO $document): self
    {
        $object = $document->object;
        $eventType = $document->eventType();

        try {
            $amountMinor = GatewayAmount::minor($object->amount->value);
            $capturedAt = null === $object->capturedAt ? null : GatewayInstant::parse($object->capturedAt);
        } catch (GatewayProtocolViolation) {
            throw PaymentApplicationRejected::invalidDocument();
        }
        if ($amountMinor <= 0) {
            throw PaymentApplicationRejected::invalidDocument();
        }
        if (PaymentWebhookEventType::PaymentSucceeded === $eventType && null === $capturedAt) {
            // A captured payment always carries the instant the later money and
            // deadline rules are compared to; without it nothing can be applied.
            throw PaymentApplicationRejected::invalidDocument();
        }

        $paymentEvent = PaymentWebhookEventType::RefundSucceeded !== $eventType;
        $metadata = $object->metadata;
        $version = null === $metadata?->paymentVersion ? null : (int) $metadata->paymentVersion;

        return new self(
            $eventType,
            $object->id,
            $paymentEvent ? $object->id : $object->paymentId,
            $amountMinor,
            $object->amount->currency,
            $capturedAt,
            $metadata?->paymentAttemptId,
            $metadata?->orderId,
            $version,
        );
    }
}
