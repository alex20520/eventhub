<?php

declare(strict_types=1);

namespace App\Payment\DTO\Input;

use App\Payment\Integration\Gateway\GatewayInstant;
use App\Payment\Integration\Gateway\GatewayNotificationWire;
use Symfony\Component\Serializer\Attribute\SerializedName;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * The `object` member of a signed notification: a gateway payment or a refund.
 *
 * Both documents carry an id, a status and an amount. A payment also carries
 * the attempt metadata and, when captured, an absolute capture time; a refund
 * carries the gateway payment it belongs to. Crossrefs between the event type
 * and the required members belong to the inbox use case, because they depend on
 * the signed `event` value.
 */
final readonly class GatewayNotificationObjectInputDTO
{
    public function __construct(
        #[Assert\NotBlank]
        #[Assert\Regex(GatewayNotificationWire::ID_PATTERN)]
        public string $id,
        #[Assert\NotBlank]
        #[Assert\Choice(choices: GatewayNotificationWire::OBJECT_STATUSES)]
        public string $status,
        #[Assert\NotNull]
        #[Assert\Valid]
        public GatewayNotificationAmountInputDTO $amount,
        #[Assert\Valid]
        public ?GatewayNotificationMetadataInputDTO $metadata = null,
        #[Assert\Regex(GatewayInstant::PATTERN)]
        #[SerializedName('captured_at')]
        public ?string $capturedAt = null,
        #[Assert\Regex(GatewayNotificationWire::ID_PATTERN)]
        #[SerializedName('payment_id')]
        public ?string $paymentId = null,
    ) {
    }
}
