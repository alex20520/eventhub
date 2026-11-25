<?php

declare(strict_types=1);

namespace App\Event\DTO\Output;

use App\Event\EventContent;
use App\Event\RelatedSpeaker;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;

#[OA\Schema(required: ['sourceId', 'title', 'description', 'startsAt', 'timezone', 'capacity'])]
final readonly class EventOutputDTO
{
    /** @param list<EventSpeakerOutputDTO> $speakers */
    public function __construct(
        public string $sourceId,
        public string $title,
        public string $description,
        #[OA\Property(format: 'date-time')]
        public string $startsAt,
        public string $timezone,
        public int $capacity,
        public ?string $titleEn = null,
        public ?string $descriptionEn = null,
        #[OA\Property(type: 'array', items: new OA\Items(ref: new Model(type: EventSpeakerOutputDTO::class, name: 'EventSpeakerView')))]
        public array $speakers = [],
        #[OA\Property(anyOf: [new OA\Schema(ref: new Model(type: EventVenueOutputDTO::class, name: 'EventVenueView')), new OA\Schema(type: 'null')])]
        public ?EventVenueOutputDTO $venue = null,
        #[OA\Property(ref: new Model(type: EventAvailabilityOutputDTO::class, name: 'EventAvailability'))]
        public ?EventAvailabilityOutputDTO $availability = null,
    ) {
    }

    public static function fromEvent(EventContent $event): self
    {
        $ru = $event->translations['ru'] ?? null;
        $en = $event->translations['en'] ?? null;

        return new self(
            sourceId: $event->sourceId,
            title: (string) ($ru?->title ?? ''),
            description: (string) ($ru?->description ?? ''),
            startsAt: $event->startsAt->format(\DateTimeInterface::RFC3339),
            timezone: $event->timezone,
            capacity: $event->capacity,
            titleEn: $en?->title,
            descriptionEn: $en?->description,
            speakers: array_map(static fn (RelatedSpeaker $related): EventSpeakerOutputDTO => new EventSpeakerOutputDTO(
                $related->speaker->sourceId,
                $related->position,
                $related->speaker->name,
                $related->speaker->bioRu,
                $related->speaker->bioEn,
            ), $event->speakers),
            venue: null === $event->venue ? null : new EventVenueOutputDTO($event->venue->name, $event->venue->address),
            availability: null === $event->availability ? null : EventAvailabilityOutputDTO::fromAvailability($event->availability),
        );
    }
}
