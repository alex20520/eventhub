<?php

declare(strict_types=1);

namespace App\Registration\Repository;

use Doctrine\DBAL\Connection;

/**
 * Read side of the reschedule notices: which seats of one event are entitled to
 * a letter about an accepted start-time move.
 *
 * The producer runs inside the import transaction after the shared
 * `event_content` row lock, so both queries see the seats of the accepted batch
 * and use the database clock of that moment.
 */
final readonly class RescheduleRecipientsRepository
{
    public function __construct(private Connection $connection)
    {
    }

    /**
     * The exact moment the move is accepted, read from the database clock.
     * Microseconds are kept on purpose: a reservation that lapsed just before
     * the move must not receive a notice even when no worker has flipped its
     * status to `expired` yet.
     */
    public function acceptedAt(): \DateTimeImmutable
    {
        return new \DateTimeImmutable((string) $this->connection->fetchOne('SELECT clock_timestamp()'));
    }

    /**
     * Distinct normalized emails of the seats that hold a place at $acceptedAt:
     * confirmed seats and reservations whose hold is still valid. Cancelled,
     * explicitly expired and already lapsed reservations never appear. A
     * participant account is not required (colleagues registered before their
     * first login keep participant_id = null), and a representative without an
     * own seat has no row here, so it cannot become a recipient by itself.
     *
     * @return list<string>
     */
    public function emailsHoldingSeats(string $eventId, \DateTimeImmutable $acceptedAt): array
    {
        return $this->connection->fetchFirstColumn(
            "SELECT DISTINCT normalized_email
             FROM registration
             WHERE event_id = ?
               AND (status = 'confirmed' OR (status = 'pending_payment' AND hold_expires_at > ?))
             ORDER BY normalized_email",
            [$eventId, $acceptedAt->format('Y-m-d H:i:s.uP')],
        );
    }
}
