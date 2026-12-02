<?php

declare(strict_types=1);

namespace App\Registration;

/** Общие временные правила preview и команды; право проверяется до их вызова. */
final class CancellationAvailability
{
    public const int CUTOFF_MINUTES = 15;

    public static function cutoffAt(\DateTimeImmutable $startsAt): \DateTimeImmutable
    {
        return $startsAt->modify('-'.self::CUTOFF_MINUTES.' minutes');
    }

    /** @return 'cancelled'|'expired'|'cancellation_closed'|null */
    public static function reason(string $status, ?\DateTimeImmutable $holdExpiresAt, \DateTimeImmutable $startsAt, \DateTimeImmutable $now): ?string
    {
        if (RegistrationStatus::Cancelled->value === $status) {
            return 'cancelled';
        }
        if (RegistrationStatus::Confirmed->value !== $status
            && (RegistrationStatus::PendingPayment->value !== $status || null === $holdExpiresAt || $holdExpiresAt <= $now)) {
            return 'expired';
        }

        return $now > self::cutoffAt($startsAt) ? 'cancellation_closed' : null;
    }
}
