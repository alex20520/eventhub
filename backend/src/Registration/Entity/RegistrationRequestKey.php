<?php

declare(strict_types=1);

namespace App\Registration\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'registration_request_key')]
#[ORM\UniqueConstraint(name: 'uniq_registration_request_key', columns: ['owner_id', 'operation', 'idempotency_key'])]
class RegistrationRequestKey
{
    /** @param array<string, mixed> $responseSnapshot */
    public function __construct(
        #[ORM\Id]
        #[ORM\Column(type: Types::GUID)]
        private string $id,
        #[ORM\Column(name: 'owner_id', type: Types::GUID)]
        private string $ownerId,
        #[ORM\Column(length: 100)]
        private string $operation,
        #[ORM\Column(name: 'idempotency_key', length: 255)]
        private string $idempotencyKey,
        #[ORM\Column(name: 'request_hash', length: 64, options: ['fixed' => true])]
        private string $requestHash,
        #[ORM\ManyToOne(targetEntity: RegistrationGroup::class)]
        #[ORM\JoinColumn(name: 'group_id', nullable: false, onDelete: 'CASCADE')]
        private RegistrationGroup $group,
        #[ORM\Column(name: 'response_snapshot', type: Types::JSON)]
        private array $responseSnapshot,
        #[ORM\Column(name: 'created_at', type: Types::DATETIMETZ_IMMUTABLE, options: ['default' => 'CURRENT_TIMESTAMP'])]
        private \DateTimeImmutable $createdAt,
    ) {
    }
}
