<?php

declare(strict_types=1);

namespace App\Registration;

enum RegistrationStatus: string
{
    case PendingPayment = 'pending_payment';
    case Confirmed = 'confirmed';
    case Expired = 'expired';
    case Cancelled = 'cancelled';

    /** Pending payments also require an unexpired hold; status alone is not enough. */
    public const OCCUPYING = [self::Confirmed->value, self::PendingPayment->value];

    public function occupiesSeat(): bool
    {
        return $this === self::Confirmed || $this === self::PendingPayment;
    }
}
