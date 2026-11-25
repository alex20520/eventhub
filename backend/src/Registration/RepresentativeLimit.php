<?php

declare(strict_types=1);

namespace App\Registration;

use App\Registration\Exception\RegistrationRejected;
use App\Registration\Repository\SeatLedger;

/** Call under the event row lock to keep the limit check atomic with seat creation. */
final readonly class RepresentativeLimit
{
    public const MAX_SEATS = 5;

    public function __construct(private SeatLedger $ledger)
    {
    }

    public function remaining(string $eventId, string $authorId, \DateTimeImmutable $at): int
    {
        return max(0, self::MAX_SEATS - $this->ledger->seatsHeldBy($eventId, $authorId, $at));
    }

    public function ensureRoom(string $eventId, string $authorId, int $requestedSeats, \DateTimeImmutable $at): void
    {
        $remaining = $this->remaining($eventId, $authorId, $at);

        if ($requestedSeats > $remaining) {
            throw RegistrationRejected::representativeLimitExceeded(self::MAX_SEATS, $remaining);
        }
    }
}
