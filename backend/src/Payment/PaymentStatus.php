<?php

declare(strict_types=1);

namespace App\Payment;

/**
 * What is known about one gateway payment attempt.
 *
 * `Created` is the absence of an external result: the attempt row and its exact
 * POST body exist, but nothing has been sent yet. `Uncertain` is the opposite
 * kind of missing fact: the POST left EventHub and its outcome is unknown
 * (for example `timeout_commit`), so a retry must replay the same key and body
 * instead of starting a second payment. The remaining cases are gateway facts.
 */
enum PaymentStatus: string
{
    case Created = 'created';
    case Uncertain = 'uncertain';
    case Pending = 'pending';
    case Succeeded = 'succeeded';
    case Failed = 'failed';
    case Expired = 'expired';

    /** No gateway fact is stored yet, so the stored POST has not been replayed. */
    public function hasExternalOutcome(): bool
    {
        return $this !== self::Created;
    }
}
