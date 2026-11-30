<?php

declare(strict_types=1);

namespace App\Payment\Integration\Gateway;

/**
 * The validated external facts of one gateway payment creation answer.
 *
 * `status` keeps the gateway vocabulary (`pending`, `succeeded`, `canceled`),
 * while the local attempt state is chosen by the payment use case. The amount
 * and currency were already checked against the stored attempt snapshot.
 */
final readonly class GatewayPayment
{
    public function __construct(
        public string $id,
        public string $status,
        public int $amountMinor,
        public string $currency,
        public ?string $redirectUrl,
        public ?\DateTimeImmutable $capturedAt,
        public string $failureCode,
        public string $failureMessage,
        public bool $expired,
    ) {
    }
}
