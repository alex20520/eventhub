<?php

declare(strict_types=1);

namespace App\Payment\DTO\Output;

/**
 * The acknowledgement of one accepted gateway notification.
 *
 * A 2xx answer says only that the signed notification is stored durably. It is
 * not a confirmation of seats, an accounting decision or a completed refund:
 * those are applied later from the stored row. `duplicate` tells an operator
 * that this delivery repeated an already accepted notification id with the same
 * bytes, so no additional work was created.
 */
final readonly class GatewayNotificationOutputDTO
{
    public function __construct(
        public string $status,
        public string $eventId,
        public bool $duplicate,
    ) {
    }
}
