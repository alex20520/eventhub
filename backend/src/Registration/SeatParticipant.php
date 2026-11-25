<?php

declare(strict_types=1);

namespace App\Registration;

use App\Identity\EmailAddress;

final readonly class SeatParticipant
{
    public function __construct(public string $name, public string $email)
    {
    }

    public function normalizedEmail(): string
    {
        return EmailAddress::normalize($this->email);
    }
}
