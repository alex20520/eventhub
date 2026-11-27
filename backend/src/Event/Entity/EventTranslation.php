<?php

declare(strict_types=1);

namespace App\Event\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'event_translation')]
class EventTranslation
{
    #[ORM\Id]
    #[ORM\ManyToOne(targetEntity: Event::class, inversedBy: 'translations')]
    #[ORM\JoinColumn(name: 'event_id', referencedColumnName: 'source_id', onDelete: 'CASCADE')]
    private Event $event;

    #[ORM\Id]
    #[ORM\Column(type: Types::STRING, length: 2)]
    private string $locale;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $title = null;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $description = null;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $summary = null;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $programme = null;

    public function __construct(Event $event, string $locale)
    {
        $this->event = $event;
        $this->locale = $locale;
    }

    public function setTexts(?string $title, ?string $description, ?string $programme, ?string $summary = null): void
    {
        $this->title = $title;
        $this->description = $description;
        $this->programme = $programme;
        $this->summary = $summary;
    }

    public function getLocale(): string
    {
        return $this->locale;
    }

    public function getTitle(): ?string
    {
        return $this->title;
    }

    public function getDescription(): ?string
    {
        return $this->description;
    }

    public function getProgramme(): ?string
    {
        return $this->programme;
    }

    public function getSummary(): ?string
    {
        return $this->summary;
    }
}
