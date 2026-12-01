<?php

declare(strict_types=1);

namespace App\Registration\Entity;

use App\Event\Entity\Event;
use App\Event\Type\BigIntIntType;
use App\Registration\RegistrationStatus;
use App\Registration\Type\DateTimeImmutableMicroType;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'registration')]
#[ORM\UniqueConstraint(name: 'uniq_registration_active_seat', columns: ['event_id', 'normalized_email'], options: ['where' => "((status)::text = ANY ((ARRAY['confirmed'::character varying, 'pending_payment'::character varying])::text[]))"])]
#[ORM\Index(name: 'idx_registration_event_occupancy', columns: ['event_id', 'status', 'hold_expires_at'])]
#[ORM\Index(name: 'idx_registration_event_author', columns: ['event_id', 'created_by', 'status', 'hold_expires_at'])]
#[ORM\Index(name: 'idx_registration_participant', columns: ['participant_id', 'status'])]
class Registration
{
    #[ORM\Column(name: 'cancelled_at', type: DateTimeImmutableMicroType::NAME, precision: 6, nullable: true)]
    private ?\DateTimeImmutable $cancelledAt = null;

    #[ORM\Column(name: 'expired_at', type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $expiredAt = null;

    #[ORM\Column(type: Types::INTEGER, options: ['default' => 1])]
    private int $version = 1;

    #[ORM\ManyToOne(targetEntity: Event::class)]
    #[ORM\JoinColumn(name: 'event_id', referencedColumnName: 'source_id', nullable: false, onDelete: 'RESTRICT')]
    private Event $event;

    public function __construct(
        #[ORM\Id]
        #[ORM\Column(type: Types::GUID)]
        private string $id,
        #[ORM\ManyToOne(targetEntity: RegistrationGroup::class)]
        #[ORM\JoinColumn(name: 'group_id', nullable: false, onDelete: 'CASCADE')]
        private RegistrationGroup $group,
        #[ORM\Column(name: 'created_by', type: Types::GUID)]
        private string $createdBy,
        #[ORM\Column(name: 'participant_id', type: Types::GUID, nullable: true)]
        private ?string $participantId,
        #[ORM\Column(name: 'normalized_email', length: 320)]
        private string $normalizedEmail,
        #[ORM\Column(name: 'participant_email_snapshot', length: 320)]
        private string $participantEmailSnapshot,
        #[ORM\Column(name: 'participant_name_snapshot', length: 200)]
        private string $participantNameSnapshot,
        #[ORM\Column(length: 20, enumType: RegistrationStatus::class)]
        private RegistrationStatus $status,
        #[ORM\Column(name: 'price_amount_minor', type: BigIntIntType::NAME)]
        private int $priceAmountMinor,
        #[ORM\Column(name: 'price_currency', length: 3, nullable: true)]
        private ?string $priceCurrency,
        #[ORM\Column(name: 'hold_created_at', type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
        private ?\DateTimeImmutable $holdCreatedAt,
        #[ORM\Column(name: 'hold_expires_at', type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
        private ?\DateTimeImmutable $holdExpiresAt,
        #[ORM\Column(name: 'confirmed_at', type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
        private ?\DateTimeImmutable $confirmedAt,
        #[ORM\Column(name: 'created_at', type: Types::DATETIMETZ_IMMUTABLE, options: ['default' => 'CURRENT_TIMESTAMP'])]
        private \DateTimeImmutable $createdAt,
        #[ORM\Column(name: 'updated_at', type: Types::DATETIMETZ_IMMUTABLE, options: ['default' => 'CURRENT_TIMESTAMP'])]
        private \DateTimeImmutable $updatedAt,
    ) {
        $this->event = $group->getEvent();
    }

    public function getId(): string
    {
        return $this->id;
    }

    public function getGroup(): RegistrationGroup
    {
        return $this->group;
    }

    public function getNormalizedEmail(): string
    {
        return $this->normalizedEmail;
    }

    public function getStatus(): RegistrationStatus
    {
        return $this->status;
    }

    public function getCancelledAt(): ?\DateTimeImmutable
    {
        return $this->cancelledAt;
    }

    public function getHoldExpiresAt(): ?\DateTimeImmutable
    {
        return $this->holdExpiresAt;
    }

    public function getParticipantEmailSnapshot(): string
    {
        return $this->participantEmailSnapshot;
    }

    public function getParticipantNameSnapshot(): string
    {
        return $this->participantNameSnapshot;
    }

    /**
     * Confirms a seat that was already reserved for the captured payment.
     *
     * The reservation already holds the place, so no new occupancy, no email
     * uniqueness slot and no new hold is taken: the saved price, the original
     * hold facts and the deadline stay exactly as they were. Only a still
     * pending paid reservation can be confirmed; a cancelled or released seat
     * belongs to the late-capture rules instead of quietly coming back here.
     */
    public function confirm(\DateTimeImmutable $at): void
    {
        if (RegistrationStatus::PendingPayment !== $this->status) {
            throw new \LogicException('Only a pending paid reservation can be confirmed by a captured payment.');
        }

        $this->status = RegistrationStatus::Confirmed;
        $this->confirmedAt = $at;
        $this->updatedAt = $at;
        ++$this->version;
    }

    public function expire(\DateTimeImmutable $at): void
    {
        if (RegistrationStatus::PendingPayment !== $this->status || $this->holdExpiresAt > $at) {
            throw new \LogicException('Only a stale pending reservation can expire.');
        }

        $this->status = RegistrationStatus::Expired;
        $this->expiredAt = $at;
        $this->updatedAt = $at;
        ++$this->version;
    }

    /** Отменяет действующее место, не меняя сохранённые цены и срок. */
    public function cancel(\DateTimeImmutable $at): void
    {
        if (!in_array($this->status, [RegistrationStatus::Confirmed, RegistrationStatus::PendingPayment], true)) {
            throw new \LogicException('Only an active seat can be cancelled.');
        }

        $this->status = RegistrationStatus::Cancelled;
        $this->cancelledAt = $at;
        $this->updatedAt = $at;
        ++$this->version;
    }

    public function restoreAfterLateCapture(\DateTimeImmutable $at): void
    {
        if (!in_array($this->status, [RegistrationStatus::PendingPayment, RegistrationStatus::Expired], true)) {
            throw new \LogicException('Only a released paid reservation can be restored by a late capture.');
        }

        $this->status = RegistrationStatus::Confirmed;
        $this->confirmedAt = $at;
        $this->updatedAt = $at;
        ++$this->version;
    }
}
