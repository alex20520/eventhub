<?php

declare(strict_types=1);

namespace App\Event;

/**
 * Immutable full event content snapshot imported from Bitrix. Shared with the
 * use cases and the Bitrix adapter; no ORM, HTTP or OpenAPI dependencies.
 */
final readonly class EventContent
{
    /**
     * @param array<string, EventTranslationContent> $translations keyed by locale (ru required, en optional)
     * @param list<RelatedSpeaker> $speakers
     */
    public function __construct(
        public string $sourceId,
        public int $sourceVersion,
        public bool $published,
        public \DateTimeImmutable $startsAt,
        public string $timezone,
        public int $capacity,
        public string $format,
        public string $cityCode,
        public string $topicCode,
        public ?int $priceAmountMinor,
        public ?string $priceCurrency,
        public ?\DateTimeImmutable $registrationOpensAt,
        public ?string $organizerId,
        public ?string $coverImageUrl,
        public array $translations,
        public ?VenueContent $venue,
        public array $speakers,
        public ?\App\Registration\Availability $availability = null,
        public ?array $programmeItems = null,
        public ?\DateTimeImmutable $endsAt = null,
    ) {
    }

    /** Returns a copy with the Identity organizer assignment composed in. */
    public function withOrganizerId(?string $organizerId): static
    {
        return new static(
            sourceId: $this->sourceId,
            sourceVersion: $this->sourceVersion,
            published: $this->published,
            startsAt: $this->startsAt,
            timezone: $this->timezone,
            capacity: $this->capacity,
            format: $this->format,
            cityCode: $this->cityCode,
            topicCode: $this->topicCode,
            priceAmountMinor: $this->priceAmountMinor,
            priceCurrency: $this->priceCurrency,
            registrationOpensAt: $this->registrationOpensAt,
            organizerId: $organizerId,
            coverImageUrl: $this->coverImageUrl,
            translations: $this->translations,
            venue: $this->venue,
            speakers: $this->speakers,
            availability: $this->availability,
            programmeItems: $this->programmeItems,
            endsAt: $this->endsAt,
        );
    }
}
