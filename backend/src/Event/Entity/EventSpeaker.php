<?php

declare(strict_types=1);

namespace App\Event\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'event_speaker')]
#[ORM\UniqueConstraint(name: 'uniq_event_speaker_position', columns: ['event_id', 'position'])]
class EventSpeaker
{
    #[ORM\Id]
    #[ORM\ManyToOne(targetEntity: Event::class, inversedBy: 'speakers')]
    #[ORM\JoinColumn(name: 'event_id', referencedColumnName: 'source_id', onDelete: 'CASCADE')]
    private Event $event;

    #[ORM\Id]
    #[ORM\ManyToOne(targetEntity: Speaker::class)]
    #[ORM\JoinColumn(name: 'speaker_id', referencedColumnName: 'source_id', onDelete: 'RESTRICT')]
    private Speaker $speaker;

    #[ORM\Column(type: Types::INTEGER)]
    private int $position;

    public function __construct(Event $event, Speaker $speaker, int $position)
    {
        $this->event = $event;
        $this->speaker = $speaker;
        $this->position = $position;
    }

    public function getEvent(): Event
    {
        return $this->event;
    }

    public function getSpeaker(): Speaker
    {
        return $this->speaker;
    }

    public function getPosition(): int
    {
        return $this->position;
    }
}
