<?php

declare(strict_types=1);

namespace App\Event\Entity;

use App\Event\Type\BigIntIntType;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * Durable fact of one accepted start-time move of an event.
 *
 * Event keeps only the current projection. This row preserves the previous and
 * the new absolute start together with the IANA timezones of the two accepted
 * snapshots, so a later timezone-only edit cannot rewrite the historical fact.
 * The accepted source version orders the facts of one event: ImportEvent drops
 * repeated and stale versions, so accepted versions strictly grow and the
 * latest reschedule is the row with the highest sourceVersion.
 *
 * Rows are written by the shared import inside the batch transaction; they are
 * never updated afterwards.
 */
#[ORM\Entity]
#[ORM\Table(name: 'event_reschedule')]
#[ORM\UniqueConstraint(name: 'uniq_event_reschedule_version', columns: ['event_id', 'source_version'])]
#[ORM\Index(name: 'idx_event_reschedule_event', columns: ['event_id'])]
class EventReschedule
{
    public function __construct(
        #[ORM\Id]
        #[ORM\Column(name: 'reschedule_id', type: Types::GUID)]
        private string $rescheduleId,
        #[ORM\ManyToOne(targetEntity: Event::class)]
        #[ORM\JoinColumn(name: 'event_id', referencedColumnName: 'source_id', nullable: false, onDelete: 'CASCADE', foreignKeyName: 'fk_event_reschedule_event')]
        private Event $event,
        #[ORM\Column(name: 'source_version', type: BigIntIntType::NAME)]
        private int $sourceVersion,
        #[ORM\Column(name: 'old_starts_at', type: Types::DATETIMETZ_IMMUTABLE)]
        private \DateTimeImmutable $oldStartsAt,
        #[ORM\Column(name: 'new_starts_at', type: Types::DATETIMETZ_IMMUTABLE)]
        private \DateTimeImmutable $newStartsAt,
        #[ORM\Column(name: 'old_timezone', type: Types::STRING, length: 100)]
        private string $oldTimezone,
        #[ORM\Column(name: 'new_timezone', type: Types::STRING, length: 100)]
        private string $newTimezone,
    ) {
    }

    public function getRescheduleId(): string
    {
        return $this->rescheduleId;
    }

    public function getEvent(): Event
    {
        return $this->event;
    }

    public function getSourceVersion(): int
    {
        return $this->sourceVersion;
    }

    public function getOldStartsAt(): \DateTimeImmutable
    {
        return $this->oldStartsAt;
    }

    public function getNewStartsAt(): \DateTimeImmutable
    {
        return $this->newStartsAt;
    }

    public function getOldTimezone(): string
    {
        return $this->oldTimezone;
    }

    public function getNewTimezone(): string
    {
        return $this->newTimezone;
    }
}
