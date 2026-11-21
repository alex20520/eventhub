<?php

declare(strict_types=1);

namespace App\Identity\Entity;

use App\Event\Entity\Event;
use Doctrine\ORM\Mapping as ORM;

/**
 * Projection of the CMS organizer assignment for one event. The source sends
 * a stable Bitrix user ID; Identity keeps it next to the event projection so
 * import never loses the assignment. One organizer per event.
 */
#[ORM\Entity]
#[ORM\Table(name: 'organizer_assignment')]
class OrganizerAssignment
{
    #[ORM\Id]
    #[ORM\OneToOne(targetEntity: Event::class)]
    #[ORM\JoinColumn(name: 'event_id', referencedColumnName: 'source_id', nullable: false, onDelete: 'CASCADE')]
    private Event $event;

    #[ORM\Column(name: 'organizer_source_id', type: 'string', length: 100)]
    private string $organizerSourceId;

    public function __construct(Event $event, string $organizerSourceId)
    {
        $this->event = $event;
        $this->organizerSourceId = $organizerSourceId;
    }

    public function getEventId(): string
    {
        return $this->event->getSourceId();
    }

    public function getOrganizerSourceId(): string
    {
        return $this->organizerSourceId;
    }

    public function setOrganizerSourceId(string $organizerSourceId): void
    {
        $this->organizerSourceId = $organizerSourceId;
    }
}
