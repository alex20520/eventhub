<?php

declare(strict_types=1);

namespace App\Registration\Entity;

use App\Registration\RegistrationStatus;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'registration_history')]
#[ORM\Index(name: 'idx_registration_history_seat', columns: ['registration_id', 'occurred_at'])]
class RegistrationHistory
{
    public function __construct(
        #[ORM\Id]
        #[ORM\Column(type: Types::GUID)]
        private string $id,
        #[ORM\ManyToOne(targetEntity: Registration::class)]
        #[ORM\JoinColumn(name: 'registration_id', nullable: false, onDelete: 'CASCADE')]
        private Registration $registration,
        #[ORM\Column(name: 'from_status', length: 20, nullable: true, enumType: RegistrationStatus::class)]
        private ?RegistrationStatus $fromStatus,
        #[ORM\Column(name: 'to_status', length: 20, enumType: RegistrationStatus::class)]
        private RegistrationStatus $toStatus,
        #[ORM\Column(name: 'actor_id', type: Types::GUID, nullable: true)]
        private ?string $actorId,
        #[ORM\Column(name: 'occurred_at', type: Types::DATETIMETZ_IMMUTABLE)]
        private \DateTimeImmutable $occurredAt,
    ) {
    }
}
