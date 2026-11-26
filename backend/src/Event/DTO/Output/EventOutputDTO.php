<?php

declare(strict_types=1);

namespace App\Event\DTO\Output;

use App\Event\Documentation\EventPriceProperty;
use App\Event\EventContent;
use App\Event\RelatedSpeaker;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;

#[OA\Schema(required: ['sourceId', 'title', 'description', 'startsAt', 'timezone', 'capacity', 'programme', 'amountMinor', 'currency', 'registrationOpensAt', 'availability'])]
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
        public ?string $programme,
        #[EventPriceProperty]
        public int|string $amountMinor,
        #[OA\Property(pattern: '^[A-Z]{3}$')]
        public ?string $currency,
        #[OA\Property(format: 'date-time')]
        public ?string $registrationOpensAt,
        #[OA\Property(ref: new Model(type: EventAvailabilityOutputDTO::class, name: 'EventAvailability'))]
        public EventAvailabilityOutputDTO $availability,
        public ?string $titleEn = null,
        public ?string $descriptionEn = null,
        #[OA\Property(type: 'array', items: new OA\Items(ref: new Model(type: EventSpeakerOutputDTO::class, name: 'EventSpeakerView')))]
        public array $speakers = [],
        #[OA\Property(anyOf: [new OA\Schema(ref: new Model(type: EventVenueOutputDTO::class, name: 'EventVenueView')), new OA\Schema(type: 'null')])]
        public ?EventVenueOutputDTO $venue = null,
    ) {
    }

    public static function fromEvent(EventContent $event, string $locale): self
    {
        $ru = $event->translations['ru'] ?? null;
        $en = $event->translations['en'] ?? null;
        $requested = $event->translations[$locale] ?? null;
        $price = $event->priceAmountMinor ?? 0;

        return new self(
            sourceId: $event->sourceId,
            title: $requested?->title ?? $ru?->title ?? '',
            description: $requested?->description ?? $ru?->description ?? '',
            startsAt: $event->startsAt->setTimezone(new \DateTimeZone($event->timezone))->format(\DateTimeInterface::RFC3339),
            timezone: $event->timezone,
            capacity: $event->capacity,
            programme: $requested?->programme ?? $ru?->programme,
            amountMinor: $price <= 9007199254740991 ? $price : (string) $price,
            currency: 0 === $price ? null : $event->priceCurrency,
            registrationOpensAt: $event->registrationOpensAt?->setTimezone(new \DateTimeZone($event->timezone))->format(\DateTimeInterface::RFC3339),
            titleEn: $en?->title,
            descriptionEn: $en?->description,
            speakers: array_map(static fn (RelatedSpeaker $related): EventSpeakerOutputDTO => new EventSpeakerOutputDTO(
                $related->speaker->sourceId,
                $related->position,
                $related->speaker->name,
                $related->speaker->bioRu,
                $related->speaker->bioEn,
                ('en' === $locale ? $related->speaker->bioEn : null) ?? $related->speaker->bioRu,
            ), $event->speakers),
            venue: null === $event->venue ? null : new EventVenueOutputDTO($event->venue->name, $event->venue->address),
            availability: EventAvailabilityOutputDTO::fromAvailability($event->availability ?? throw new \LogicException('Event details require live availability.')),
        );
    }
}
