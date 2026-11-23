<?php

declare(strict_types=1);

namespace App\Event\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'bitrix_import_job')]
#[ORM\Index(name: 'bitrix_import_job_ready', columns: ['available_at', 'event_id'], options: ['where' => '(completed_at IS NULL)'])]
final class BitrixImportJob
{
    #[ORM\Id]
    #[ORM\Column(name: 'event_id', length: 100)]
    private string $eventId;

    #[ORM\Column(name: 'source_id', length: 100)]
    private string $sourceId;

    #[ORM\Column(options: ['default' => 0])]
    private int $attempts;

    #[ORM\Column(name: 'available_at', type: Types::DATETIME_IMMUTABLE, options: ['default' => 'CURRENT_TIMESTAMP'])]
    private \DateTimeImmutable $availableAt;

    #[ORM\Column(name: 'lease_expires_at', type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $leaseExpiresAt;

    #[ORM\Column(name: 'completed_at', type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $completedAt;

    #[ORM\Column(name: 'last_error', length: 255, nullable: true)]
    private ?string $lastError;
}
