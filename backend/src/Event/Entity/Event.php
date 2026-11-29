<?php

declare(strict_types=1);

namespace App\Event\Entity;

use App\Event\EventContent;
use App\Event\Repository\EventRepository;
use App\Event\SyncStatus;
use App\Event\Type\BigIntIntType;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity(repositoryClass: EventRepository::class)]
#[ORM\Table(name: 'event_content')]
class Event
{
    #[ORM\Id]
    #[ORM\Column(name: 'source_id', type: Types::STRING, length: 100)]
    private string $sourceId;

    // Legacy columns kept for the version coexistence period; they mirror RU text.
    #[ORM\Column(type: Types::TEXT)]
    private string $title;

    #[ORM\Column(type: Types::TEXT)]
    private string $description;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $summary = null;

    #[ORM\Column(name: 'source_version', type: BigIntIntType::NAME, options: ['default' => 0])]
    private int $sourceVersion = 0;

    #[ORM\Column(type: Types::BOOLEAN, options: ['default' => true])]
    private bool $published = true;

    #[ORM\Column(name: 'starts_at', type: Types::DATETIMETZ_IMMUTABLE)]
    private \DateTimeImmutable $startsAt;

    #[ORM\Column(name: 'ends_at', type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $endsAt = null;

    #[ORM\Column(name: 'registration_opens_at', type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $registrationOpensAt = null;

    #[ORM\Column(type: Types::STRING, length: 100)]
    private string $timezone;

    #[ORM\Column(type: Types::INTEGER)]
    private int $capacity;

    #[ORM\Column(type: Types::STRING, length: 100, options: ['default' => ''])]
    private string $format = '';

    #[ORM\Column(name: 'city_code', type: Types::STRING, length: 100, options: ['default' => ''])]
    private string $cityCode = '';

    #[ORM\Column(name: 'topic_code', type: Types::STRING, length: 100, options: ['default' => ''])]
    private string $topicCode = '';

    #[ORM\Column(name: 'price_amount_minor', type: BigIntIntType::NAME, nullable: true)]
    private ?int $priceAmountMinor = null;

    #[ORM\Column(name: 'price_currency', type: Types::STRING, length: 3, nullable: true)]
    private ?string $priceCurrency = null;

    #[ORM\Column(name: 'cover_image_url', type: Types::STRING, length: 2048, nullable: true)]
    private ?string $coverImageUrl = null;

    #[ORM\Column(name: 'programme_items', type: Types::JSONB, nullable: true)]
    private ?array $programmeItems = null;

    #[ORM\ManyToOne(targetEntity: Venue::class)]
    #[ORM\JoinColumn(name: 'venue_id', referencedColumnName: 'source_id', onDelete: 'RESTRICT')]
    private ?Venue $venue = null;

    #[ORM\Column(name: 'imported_at', type: Types::DATETIMETZ_IMMUTABLE, options: ['default' => 'CURRENT_TIMESTAMP'])]
    private \DateTimeImmutable $importedAt;

    #[ORM\Column(name: 'sync_status', type: Types::STRING, length: 20, options: ['default' => SyncStatus::SYNCED])]
    private string $syncStatus = SyncStatus::SYNCED;

    #[ORM\Column(name: 'sync_conflict_detected_at', type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $syncConflictDetectedAt = null;

    #[ORM\Column(name: 'sync_conflict_details', type: Types::JSON, nullable: true)]
    private ?array $syncConflictDetails = null;

    #[ORM\Column(name: 'last_error', type: Types::TEXT, nullable: true)]
    private ?string $lastError = null;

    #[ORM\Column(name: 'last_invalid_version', type: BigIntIntType::NAME, nullable: true)]
    private ?int $lastInvalidVersion = null;

    /** @var Collection<int, EventTranslation> */
    #[ORM\OneToMany(mappedBy: 'event', targetEntity: EventTranslation::class, cascade: ['persist', 'remove'], orphanRemoval: true)]
    private Collection $translations;

    /** @var Collection<int, EventSpeaker> */
    #[ORM\OneToMany(mappedBy: 'event', targetEntity: EventSpeaker::class, cascade: ['persist', 'remove'], orphanRemoval: true)]
    private Collection $speakers;

    public function __construct(EventContent $content)
    {
        $this->sourceId = $content->sourceId;
        $this->translations = new ArrayCollection();
        $this->speakers = new ArrayCollection();
        $this->importedAt = new \DateTimeImmutable();
        $this->updateContent($content);
    }

    public function updateContent(EventContent $content): void
    {
        if ($this->sourceId !== $content->sourceId) {
            throw new \InvalidArgumentException('An event source identifier cannot change');
        }

        $ru = $content->translations['ru'] ?? null;
        $this->title = (string) ($ru?->title ?? '');
        $this->description = (string) ($ru?->description ?? '');
        $this->summary = $ru?->summary;
        $this->sourceVersion = $content->sourceVersion;
        $this->published = $content->published;
        $this->startsAt = $content->startsAt;
        $this->endsAt = $content->endsAt;
        $this->registrationOpensAt = $content->registrationOpensAt;
        $this->timezone = $content->timezone;
        $this->capacity = $content->capacity;
        $this->format = $content->format;
        $this->cityCode = $content->cityCode;
        $this->topicCode = $content->topicCode;
        $this->priceAmountMinor = $content->priceAmountMinor;
        $this->priceCurrency = $content->priceCurrency;
        $this->coverImageUrl = $content->coverImageUrl;
        $this->programmeItems = $content->programmeItems;
        // The venue association is managed by the import use case, which resolves shared entities.
        $this->lastError = null;
        $this->lastInvalidVersion = null;
        $this->importedAt = new \DateTimeImmutable();
    }

    public function recordInvalidSnapshot(int $version, string $diagnostic): void
    {
        $this->lastError = $diagnostic;
        $this->lastInvalidVersion = $version;
    }

    public function recordCapacityConflict(array $details, \DateTimeImmutable $detectedAt): void
    {
        $this->syncStatus = SyncStatus::CAPACITY_CONFLICT;
        // Preserve the first detection time across repeated conflicting imports.
        $this->syncConflictDetectedAt ??= $detectedAt;
        $this->syncConflictDetails = $details;
    }

    public function clearCapacityConflict(): void
    {
        $this->syncStatus = SyncStatus::SYNCED;
        $this->syncConflictDetectedAt = null;
        $this->syncConflictDetails = null;
    }

    public function getSyncStatus(): string
    {
        return $this->syncStatus;
    }

    public function getCapacity(): int
    {
        return $this->capacity;
    }

    /** Replace the RU/EN translation rows with the snapshot's locales. */
    public function replaceTranslations(array $translations): void
    {
        foreach ($this->translations->toArray() as $existing) {
            if (!isset($translations[$existing->getLocale()])) {
                $this->translations->removeElement($existing);
            }
        }
        foreach ($translations as $locale => $translation) {
            $existing = null;
            foreach ($this->translations->toArray() as $candidate) {
                if ($candidate->getLocale() === $locale) {
                    $existing = $candidate;
                    break;
                }
            }
            if (null === $existing) {
                $existing = new EventTranslation($this, $locale);
                $this->translations->add($existing);
            }
            $existing->setTexts($translation->title, $translation->description, $translation->programme, $translation->summary);
        }
    }

    public function toContent(): EventContent
    {
        $translations = [];
        foreach ($this->translations->toArray() as $translation) {
            $translations[$translation->getLocale()] = new \App\Event\EventTranslationContent(
                locale: $translation->getLocale(),
                title: $translation->getTitle(),
                description: $translation->getDescription(),
                programme: $translation->getProgramme(),
                summary: $translation->getSummary(),
            );
        }
        if (!isset($translations['ru'])) {
            // Rows imported before the relational projection was introduced.
            $translations['ru'] = new \App\Event\EventTranslationContent('ru', $this->title, $this->description, null, $this->summary);
        }

        $speakers = [];
        foreach ($this->speakers->toArray() as $link) {
            $speakers[] = new \App\Event\RelatedSpeaker($link->getPosition(), $link->getSpeaker()->toContent());
        }
        usort($speakers, static fn (\App\Event\RelatedSpeaker $a, \App\Event\RelatedSpeaker $b): int => $a->position <=> $b->position);

        return new EventContent(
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
            organizerId: null, // Composed by GetEvent from the Identity OrganizerAssignment projection
            coverImageUrl: $this->coverImageUrl,
            translations: $translations,
            venue: $this->venue?->toContent(),
            speakers: $speakers,
            programmeItems: $this->programmeItems,
            endsAt: $this->endsAt,
        );
    }

    public function getSourceId(): string
    {
        return $this->sourceId;
    }

    public function getSourceVersion(): int
    {
        return $this->sourceVersion;
    }

    public function getProgrammeItems(): ?array
    {
        return $this->programmeItems;
    }

    public function getEndsAt(): ?\DateTimeImmutable
    {
        return $this->endsAt;
    }

    public function getStartsAt(): \DateTimeImmutable
    {
        return $this->startsAt;
    }

    public function getTimezone(): string
    {
        return $this->timezone;
    }

    public function isPublished(): bool
    {
        return $this->published;
    }

    public function getLastError(): ?string
    {
        return $this->lastError;
    }

    public function getLastInvalidVersion(): ?int
    {
        return $this->lastInvalidVersion;
    }

    /** @return Collection<int, EventSpeaker> */
    public function getSpeakers(): Collection
    {
        return $this->speakers;
    }

    public function setVenue(?Venue $venue): void
    {
        $this->venue = $venue;
    }
}
