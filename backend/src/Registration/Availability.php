<?php

declare(strict_types=1);

namespace App\Registration;

final readonly class Availability
{
    public function __construct(
        public int $availableSeats,
        public bool $canRegister,
        public ?string $reason,
        public \DateTimeImmutable $calculatedAt,
    ) {
    }

    public static function calculate(LockedEvent $event, int $occupied): self
    {
        $conflict = $event->hasCapacityConflict() || $occupied > $event->capacity;
        $available = $conflict ? 0 : max(0, $event->capacity - $occupied);
        $reason = match (true) {
            !$event->published || $event->startsAt <= $event->now => 'registration_closed',
            !$event->isFree() && $event->now >= $event->startsAt->sub(new \DateInterval('PT15M')) => 'registration_closed',
            null !== $event->registrationOpensAt && $event->registrationOpensAt > $event->now => 'registration_not_open',
            $conflict => 'capacity_conflict',
            0 === $available => 'no_seats',
            default => null,
        };

        return new self($available, null === $reason, $reason, $event->now);
    }
}
