<?php

declare(strict_types=1);

namespace App\Payment;

/**
 * What happened to one delivery when it reached the durable inbox.
 *
 * `Stored` means this delivery created the accepted row. `Duplicate` means the
 * same notification id was accepted earlier with byte-identical content, so the
 * original work is acknowledged again without a second row. `Conflict` means
 * the id is already accepted with a different body; the accepted row is left
 * exactly as it was.
 */
enum PaymentWebhookReceipt
{
    case Stored;
    case Duplicate;
    case Conflict;
}
