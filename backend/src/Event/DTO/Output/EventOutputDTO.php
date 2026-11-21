<?php

declare(strict_types=1);

namespace App\Event\DTO\Output;

use App\Event\EventContent;
use OpenApi\Attributes as OA;

final readonly class EventOutputDTO
{
    public function __construct(
        public string $sourceId,
        public string $title,
        public string $description,
        #[OA\Property(format: 'date-time')]
        public string $startsAt,
        public string $timezone,
        public int $capacity,
    ) {
    }

    public static function fromEvent(EventContent $event): self
    {
        return new self(
            sourceId: $event->sourceId,
            title: $event->title,
            description: $event->description,
            startsAt: $event->startsAt->format(\DateTimeInterface::RFC3339),
            timezone: $event->timezone,
            capacity: $event->capacity,
        );
    }
}
