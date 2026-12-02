<?php

declare(strict_types=1);

namespace App\Event;

use App\Identity\Participant;
use App\Registration\Repository\SeatLedger;

final readonly class EventDetailsAccess
{
    public function __construct(private SeatLedger $seats)
    {
    }

    public function canReadUnpublished(string $eventId, ?Participant $user): bool
    {
        return null !== $user && $this->seats->hasEligibleOwnSeat($eventId, $user, $this->seats->preciseCurrentTime());
    }
}
