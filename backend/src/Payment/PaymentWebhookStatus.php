<?php

declare(strict_types=1);

namespace App\Payment;

/**
 * Processing state of a stored notification.
 *
 * The row is written before any payment lookup, so an early notification is
 * `Received` until a later transaction associates and applies it.
 */
enum PaymentWebhookStatus: string
{
    case Received = 'received';
    case Processed = 'processed';
    case Ignored = 'ignored';
    case Failed = 'failed';
}
