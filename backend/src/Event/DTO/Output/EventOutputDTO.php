<?php

declare(strict_types=1);

namespace App\Event\DTO\Output;

use App\Event\Documentation\EventPriceProperty;
use App\Event\EventContent;
use App\Event\ClassificationLabels;
use App\Event\RelatedSpeaker;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;

#[OA\Schema(required: ['sourceId', 'title', 'description', 'body', 'city', 'topic', 'startsAt', 'endsAt', 'timezone', 'capacity', 'programmeItems', 'amountMinor', 'currency', 'registrationOpensAt', 'availability'])]
final readonly class EventOutputDTO
{
    /** @param list<EventSpeakerOutputDTO> $speakers */
    public function __construct(
        public string $sourceId,
        public string $title,
        public string $description,
        public string $body,
        #[OA\Property(anyOf: [new OA\Schema(ref: new Model(type: EventClassificationOutputDTO::class, name: 'EventClassification')), new OA\Schema(type: 'null')])]
        public ?EventClassificationOutputDTO $city,
        #[OA\Property(anyOf: [new OA\Schema(ref: new Model(type: EventClassificationOutputDTO::class, name: 'EventClassification')), new OA\Schema(type: 'null')])]
        public ?EventClassificationOutputDTO $topic,
        #[OA\Property(format: 'date-time')]
        public string $startsAt,
        #[OA\Property(format: 'date-time')]
        public ?string $endsAt,
        public string $timezone,
        public int $capacity,
        #[OA\Property(anyOf: [new OA\Schema(type: 'array', maxItems: 100, items: new OA\Items(ref: new Model(type: ProgrammeItemOutputDTO::class, name: 'ProgrammeItem'))), new OA\Schema(type: 'null')])]
        public ?array $programmeItems,
        #[EventPriceProperty]
        public int|string $amountMinor,
        #[OA\Property(pattern: '^[A-Z]{3}$')]
        public ?string $currency,
        #[OA\Property(format: 'date-time')]
        public ?string $registrationOpensAt,
        #[OA\Property(ref: new Model(type: EventAvailabilityOutputDTO::class, name: 'EventAvailability'))]
        public EventAvailabilityOutputDTO $availability,
        #[OA\Property(type: 'array', items: new OA\Items(ref: new Model(type: EventSpeakerOutputDTO::class, name: 'EventSpeakerView')))]
        public array $speakers = [],
        #[OA\Property(anyOf: [new OA\Schema(ref: new Model(type: EventVenueOutputDTO::class, name: 'EventVenueView')), new OA\Schema(type: 'null')])]
        public ?EventVenueOutputDTO $venue = null,
    ) {
    }

    public static function fromEvent(EventContent $event, string $locale): self
    {
        $ru = $event->translations['ru'] ?? null;
        $requested = $event->translations[$locale] ?? null;
        $price = $event->priceAmountMinor ?? 0;

        return new self(
            sourceId: $event->sourceId,
            title: $requested?->title ?? $ru?->title ?? '',
            description: $requested?->summary ?? $ru?->summary ?? '',
            body: $requested?->description ?? $ru?->description ?? '',
            city: ClassificationLabels::resolve('city', $event->cityCode, $locale),
            topic: ClassificationLabels::resolve('topic', $event->topicCode, $locale),
            startsAt: $event->startsAt->setTimezone(new \DateTimeZone($event->timezone))->format(\DateTimeInterface::RFC3339),
            endsAt: $event->endsAt?->setTimezone(new \DateTimeZone($event->timezone))->format(\DateTimeInterface::RFC3339),
            timezone: $event->timezone,
            capacity: $event->capacity,
            programmeItems: $event->programmeItems === null ? null : array_map(
                static fn (array $item): ProgrammeItemOutputDTO => ProgrammeItemOutputDTO::fromSource($item, $locale, $event->timezone),
                $event->programmeItems,
            ),
            amountMinor: $price <= 9007199254740991 ? $price : (string) $price,
            currency: 0 === $price ? null : $event->priceCurrency,
            registrationOpensAt: $event->registrationOpensAt?->setTimezone(new \DateTimeZone($event->timezone))->format(\DateTimeInterface::RFC3339),
            speakers: array_map(static fn (RelatedSpeaker $related): EventSpeakerOutputDTO => new EventSpeakerOutputDTO(
                $related->speaker->sourceId,
                $related->position,
                ('en' === $locale ? $related->speaker->nameEn : null) ?? $related->speaker->name,
                ('en' === $locale ? $related->speaker->bioEn : null) ?? $related->speaker->bioRu,
            ), $event->speakers),
            venue: null === $event->venue ? null : new EventVenueOutputDTO(
                ('en' === $locale ? $event->venue->nameEn : null) ?? $event->venue->name,
                ('en' === $locale ? $event->venue->addressEn : null) ?? $event->venue->address,
            ),
            availability: EventAvailabilityOutputDTO::fromAvailability($event->availability ?? throw new \LogicException('Event details require live availability.')),
        );
    }
}
