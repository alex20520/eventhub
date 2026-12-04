<?php

declare(strict_types=1);

namespace App\Management;

use App\Registration\RegistrationStatus;

final class ParticipantStatusFilter
{
    /** @return list<string>|null null означает недопустимое значение параметра. */
    public static function parse(mixed $value = 'confirmed'): ?array
    {
        $statuses = [
            RegistrationStatus::Confirmed->value,
            RegistrationStatus::PendingPayment->value,
            RegistrationStatus::Expired->value,
            RegistrationStatus::Cancelled->value,
        ];
        if ('all' === $value) {
            return $statuses;
        }
        if (!is_string($value)) {
            return null;
        }
        $requested = explode(',', $value);
        if ([] !== array_diff($requested, $statuses)) {
            return null;
        }

        return array_values(array_intersect($statuses, $requested));
    }
}
