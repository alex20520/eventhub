<?php

declare(strict_types=1);

namespace App\Registration\Entity;

use App\Event\Type\BigIntIntType;
use App\Registration\CancellationRefundWindow;
use App\Registration\Type\DateTimeImmutableMicroType;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * Immutable snapshot of an accepted cancellation.
 *
 * Registration and RegistrationHistory answer what happened to the seat. This
 * row keeps the facts that must not change on a retry: the actor, the exact
 * cancellation moment, the event start the decision was made against, the
 * accepted event projection version and the 24-hour window outcome.
 */
#[ORM\Entity]
#[ORM\Table(name: 'registration_cancellation')]
#[ORM\UniqueConstraint(name: 'uniq_registration_cancellation_seat', columns: ['registration_id'])]
class RegistrationCancellation
{
    public function __construct(
        #[ORM\Id]
        #[ORM\Column(name: 'cancellation_id', type: Types::GUID)]
        private string $cancellationId,
        #[ORM\ManyToOne(targetEntity: Registration::class)]
        #[ORM\JoinColumn(name: 'registration_id', nullable: false, onDelete: 'CASCADE', foreignKeyName: 'fk_registration_cancellation_seat')]
        private Registration $registration,
        #[ORM\Column(name: 'actor_id', type: Types::GUID)]
        private string $actorId,
        #[ORM\Column(name: 'cancelled_at', type: DateTimeImmutableMicroType::NAME, precision: 6)]
        private \DateTimeImmutable $cancelledAt,
        #[ORM\Column(name: 'starts_at_at_cancellation', type: Types::DATETIMETZ_IMMUTABLE)]
        private \DateTimeImmutable $startsAtAtCancellation,
        #[ORM\Column(name: 'event_source_version', type: BigIntIntType::NAME)]
        private int $eventSourceVersion,
    ) {
        $this->refundWindow = CancellationRefundWindow::between($cancelledAt, $startsAtAtCancellation);
    }

    #[ORM\Column(name: 'refund_window', length: 30, enumType: CancellationRefundWindow::class)]
    private CancellationRefundWindow $refundWindow;

    public function getCancellationId(): string
    {
        return $this->cancellationId;
    }

    public function getRegistration(): Registration
    {
        return $this->registration;
    }

    public function getActorId(): string
    {
        return $this->actorId;
    }

    public function getCancelledAt(): \DateTimeImmutable
    {
        return $this->cancelledAt;
    }

    public function getStartsAtAtCancellation(): \DateTimeImmutable
    {
        return $this->startsAtAtCancellation;
    }

    public function getEventSourceVersion(): int
    {
        return $this->eventSourceVersion;
    }

    public function getRefundWindow(): CancellationRefundWindow
    {
        return $this->refundWindow;
    }
}
