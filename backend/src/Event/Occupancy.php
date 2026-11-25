<?php

declare(strict_types=1);

namespace App\Event;

interface Occupancy
{
    /** Count confirmed seats and unexpired holds. */
    public function occupiedSeats(string $eventId): int;
}
