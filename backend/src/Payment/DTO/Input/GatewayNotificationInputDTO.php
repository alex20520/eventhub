<?php

declare(strict_types=1);

namespace App\Payment\DTO\Input;

use App\Payment\Integration\Gateway\GatewayNotificationWire;
use App\Payment\PaymentWebhookEventType;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * One signed gateway notification, bound after the raw body was authenticated.
 *
 * The signature is verified over the exact request bytes before this document
 * is deserialized, so the constraints here only describe a well-formed
 * notification; they never decide whether the sender may be trusted. Only the
 * members the inbox interprets are declared: the signature already covers the
 * whole body, so an additional member the gateway may add later is ignored
 * instead of turning a valid delivery into an error.
 */
final readonly class GatewayNotificationInputDTO
{
    public function __construct(
        #[Assert\NotBlank]
        #[Assert\IdenticalTo(GatewayNotificationWire::TYPE)]
        public string $type,
        #[Assert\NotBlank]
        #[Assert\Regex(GatewayNotificationWire::ID_PATTERN)]
        public string $id,
        #[Assert\NotBlank]
        #[Assert\Choice(callback: [PaymentWebhookEventType::class, 'values'])]
        public string $event,
        #[Assert\NotNull]
        #[Assert\Valid]
        public GatewayNotificationObjectInputDTO $object,
    ) {
    }

    public function eventType(): PaymentWebhookEventType
    {
        // The choice constraint above already restricted `event` to the cases.
        return PaymentWebhookEventType::from($this->event);
    }
}
