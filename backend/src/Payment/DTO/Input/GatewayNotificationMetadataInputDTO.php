<?php

declare(strict_types=1);

namespace App\Payment\DTO\Input;

use Symfony\Component\Serializer\Attribute\SerializedName;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * The attempt metadata the gateway repeats in a signed notification.
 *
 * These are the exact strings EventHub sends when it creates the payment, so
 * the signed notification is the only way to find the local attempt before the
 * gateway payment id is known locally. That is why an early notification is
 * matched by these values and not by an external id.
 */
final readonly class GatewayNotificationMetadataInputDTO
{
    public function __construct(
        #[Assert\Uuid]
        #[SerializedName('order_id')]
        public ?string $orderId = null,
        #[Assert\Uuid]
        #[SerializedName('payment_attempt_id')]
        public ?string $paymentAttemptId = null,
        #[Assert\Regex('/\A[1-9][0-9]{0,8}\z/')]
        #[SerializedName('payment_version')]
        public ?string $paymentVersion = null,
    ) {
    }
}
