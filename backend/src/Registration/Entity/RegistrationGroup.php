<?php

declare(strict_types=1);

namespace App\Registration\Entity;

use App\Event\Entity\Event;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'registration_group')]
#[ORM\Index(name: 'idx_registration_group_event', columns: ['event_id', 'created_at'])]
class RegistrationGroup
{
    public function __construct(
        #[ORM\Id]
        #[ORM\Column(type: Types::GUID)]
        private string $id,
        #[ORM\ManyToOne(targetEntity: Event::class)]
        #[ORM\JoinColumn(name: 'event_id', referencedColumnName: 'source_id', nullable: false, onDelete: 'RESTRICT')]
        private Event $event,
        #[ORM\Column(name: 'created_by', type: Types::GUID)]
        private string $createdBy,
        #[ORM\Column(name: 'hold_expires_at', type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
        private ?\DateTimeImmutable $holdExpiresAt,
        #[ORM\Column(name: 'created_at', type: Types::DATETIMETZ_IMMUTABLE, options: ['default' => 'CURRENT_TIMESTAMP'])]
        private \DateTimeImmutable $createdAt,
    ) {
    }

    public function getId(): string
    {
        return $this->id;
    }

    public function getEvent(): Event
    {
        return $this->event;
    }

    public function getCreatedBy(): string
    {
        return $this->createdBy;
    }
}
