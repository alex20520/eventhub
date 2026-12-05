<?php

declare(strict_types=1);

namespace App\Management\Repository;

use App\Management\DTO\Output\EmployeeOccupancySummaryOutputDTO;
use App\Registration\Availability;
use App\Registration\LockedEvent;
use App\Registration\Repository\SeatLedger;
use Doctrine\DBAL\Connection;

final readonly class OccupancySummaryRepository
{
    public function __construct(private Connection $connection)
    {
    }

    public function read(string $eventId): ?EmployeeOccupancySummaryOutputDTO
    {
        $occupied = str_replace('?', 'statement_timestamp()', SeatLedger::OCCUPIED);
        // Один SQL связывает вместимость и оба счётчика общим MVCC-снимком;
        // statement_timestamp() одинаков во всём запросе и не зависит от начала транзакции.
        $row = $this->connection->fetchAssociative(
            "SELECT e.*, statement_timestamp() AS calculated_at, seats.confirmed, seats.occupied
             FROM event_content e
             CROSS JOIN LATERAL (
                 SELECT count(*) FILTER (WHERE status = 'confirmed') AS confirmed,
                     count(*) FILTER (WHERE $occupied) AS occupied
                 FROM registration WHERE event_id = e.source_id
             ) seats
             WHERE e.source_id = ?",
            [$eventId],
        );
        if (false === $row) {
            return null;
        }

        $at = new \DateTimeImmutable($row['calculated_at'])->setTimezone(new \DateTimeZone('UTC'));
        $event = LockedEvent::fromRow($row, $at);
        $confirmed = (int) $row['confirmed'];
        $occupied = (int) $row['occupied'];

        return new EmployeeOccupancySummaryOutputDTO(
            eventId: $event->sourceId,
            capacity: $event->capacity,
            confirmedSeats: $confirmed,
            heldSeats: $occupied - $confirmed,
            occupiedSeats: $occupied,
            availableSeats: Availability::calculate($event, $occupied)->availableSeats,
            capacityConflict: $event->hasCapacityConflict($occupied),
            calculatedAt: $at->format('Y-m-d\TH:i:s.uP'),
        );
    }
}
