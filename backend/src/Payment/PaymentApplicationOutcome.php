<?php

declare(strict_types=1);

namespace App\Payment;

/**
 * What one application attempt did with an accepted notification.
 *
 * `Applied` committed the single business transition of an active reservation.
 * `Duplicate` found that transition already committed, so a repeated delivery
 * changes nothing. `Ignored` is a delivery that must not change the stored
 * result, for example a refusal arriving after a captured success. `Deferred`
 * keeps the notification pending for the later task that owns its rule. `Failed`
 * means the application was refused or aborted and nothing was committed.
 */
enum PaymentApplicationOutcome: string
{
    case Applied = 'applied';
    case Duplicate = 'duplicate';
    case Ignored = 'ignored';
    case Deferred = 'deferred';
    case Failed = 'failed';
}
