<?php

declare(strict_types=1);

namespace App\Payment;

/**
 * Gateway notification types accepted by the durable inbox.
 *
 * The gateway emits exactly these `event` values; `payment.failed` does not
 * exist, a refusal arrives as `payment.canceled`.
 */
enum PaymentWebhookEventType: string
{
    case PaymentSucceeded = 'payment.succeeded';
    case PaymentCanceled = 'payment.canceled';
    case RefundSucceeded = 'refund.succeeded';

    /** @return list<string> the accepted `event` values of a signed notification */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
