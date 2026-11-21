<?php

declare(strict_types=1);

namespace App\Event;

final readonly class EventContent
{
    public function __construct(
        public string $sourceId,
        public string $title,
        public string $description,
        public \DateTimeImmutable $startsAt,
        public string $timezone,
        public int $capacity,
    ) {
    }
}
