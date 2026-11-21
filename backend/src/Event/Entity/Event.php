<?php

declare(strict_types=1);

namespace App\Event\Entity;

use App\Event\EventContent;
use App\Event\Repository\EventRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity(repositoryClass: EventRepository::class)]
#[ORM\Table(name: 'event_content')]
class Event
{
    #[ORM\Id]
    #[ORM\Column(name: 'source_id', type: Types::STRING, length: 100)]
    private string $sourceId;

    #[ORM\Column(type: Types::TEXT)]
    private string $title;

    #[ORM\Column(type: Types::TEXT)]
    private string $description;

    #[ORM\Column(name: 'starts_at', type: Types::DATETIMETZ_IMMUTABLE)]
    private \DateTimeImmutable $startsAt;

    #[ORM\Column(type: Types::STRING, length: 100)]
    private string $timezone;

    #[ORM\Column(type: Types::INTEGER)]
    private int $capacity;

    #[ORM\Column(name: 'imported_at', type: Types::DATETIMETZ_IMMUTABLE, options: ['default' => 'CURRENT_TIMESTAMP'])]
    private \DateTimeImmutable $importedAt;

    public function __construct(EventContent $content)
    {
        $this->sourceId = $content->sourceId;
        $this->updateContent($content);
    }

    public function updateContent(EventContent $content): void
    {
        if ($this->sourceId !== $content->sourceId) {
            throw new \InvalidArgumentException('An event source identifier cannot change');
        }

        $this->title = $content->title;
        $this->description = $content->description;
        $this->startsAt = $content->startsAt;
        $this->timezone = $content->timezone;
        $this->capacity = $content->capacity;
        $this->importedAt = new \DateTimeImmutable();
    }

    public function toContent(): EventContent
    {
        return new EventContent(
            sourceId: $this->sourceId,
            title: $this->title,
            description: $this->description,
            startsAt: $this->startsAt,
            timezone: $this->timezone,
            capacity: $this->capacity,
        );
    }
}
