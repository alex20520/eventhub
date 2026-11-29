<?php

declare(strict_types=1);

namespace App\Notification;

use App\Event\Entity\EventReschedule;
use App\Registration\Repository\RescheduleRecipientsRepository;

/**
 * Producer of the `event_rescheduled` business tasks for one accepted move.
 *
 * It runs inside the import transaction, under the shared event row lock and
 * after the move was accepted, and writes the tasks with the existing
 * `email_delivery` queue on the import's own connection: a failed batch rolls
 * back the content, the move and its tasks together. No SMTP call is made here;
 * `DeliverEmail` sends the stored task later.
 *
 * The payload is a snapshot of that concrete move (title, new absolute start,
 * IANA timezone), so a letter is never rewritten by a later import or by a
 * second move, and it does not depend on the group or its composition.
 */
final readonly class RescheduleNotices
{
    public const TEMPLATE = 'event_rescheduled';

    public function __construct(
        private EmailQueue $emails,
        private RescheduleRecipientsRepository $recipients,
    ) {
    }

    /**
     * One task per distinct normalized recipient email of that concrete move.
     * The deduplication key is event + reschedule + address, so repeating the
     * same accepted move or its processing finds the existing task instead of
     * adding another one.
     */
    public function record(EventReschedule $reschedule, string $eventTitle): void
    {
        $eventId = $reschedule->getEvent()->getSourceId();
        $acceptedAt = $this->recipients->acceptedAt();
        $newTimezone = $reschedule->getNewTimezone();

        $payload = [
            'event_id' => $eventId,
            'reschedule_id' => $reschedule->getRescheduleId(),
            'event_title' => $eventTitle,
            // Absolute instant written with the offset of the move's own IANA
            // zone; the worker formats the local text from the same zone.
            'starts_at' => $reschedule->getNewStartsAt()
                ->setTimezone(new \DateTimeZone($newTimezone))
                ->format(\DateTimeInterface::ATOM),
            'timezone' => $newTimezone,
        ];

        foreach ($this->recipients->emailsHoldingSeats($eventId, $acceptedAt) as $email) {
            $this->emails->enqueue(
                'event-reschedule:'.$eventId.':'.$reschedule->getRescheduleId().':'.$email,
                $email,
                self::TEMPLATE,
                $payload,
            );
        }
    }
}
