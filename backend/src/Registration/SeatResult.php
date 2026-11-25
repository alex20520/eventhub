<?php

declare(strict_types=1);

namespace App\Registration;

final readonly class SeatResult
{
    public function __construct(
        public string $registrationId,
        public string $participantName,
        public RegistrationStatus $status,
        public int $amountMinor,
        public ?string $currency,
    ) {
    }
}
