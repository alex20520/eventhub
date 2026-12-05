<?php

declare(strict_types=1);

namespace App\Management;

use App\Identity\EmployeeFeatureAccess;
use App\Identity\Participant;
use App\Registration\Availability;
use App\Registration\LockedEvent;
use App\Registration\Repository\SeatLedger;
use Doctrine\DBAL\Connection;

final readonly class EventList
{
    public function __construct(private Connection $db, private EmployeeFeatureAccess $features) {}

    public function read(?string $organizerUserId, string $locale, int $page, int $size, Participant $user): ManagementEvents
    {
        $scope = null === $organizerUserId ? '' : 'JOIN organizer_assignment a ON a.event_id = e.source_id
            JOIN identity_user u ON u.organizer_source_id = a.organizer_source_id AND u.id = ?';
        $occupied = str_replace('?', 'statement_timestamp()', SeatLedger::OCCUPIED);
        $params = null === $organizerUserId ? [] : [$organizerUserId];
        $rows = $this->db->fetchAllAssociative(
            "WITH scoped AS (SELECT e.source_id, e.starts_at FROM event_content e $scope),
             selected AS (SELECT * FROM scoped ORDER BY starts_at, source_id LIMIT ? OFFSET ?)
             SELECT n.total, e.*, coalesce(t.title, e.title) AS localized_title, statement_timestamp() AS at,
                 (SELECT count(*) FROM registration WHERE event_id = e.source_id AND $occupied) AS occupied
             FROM (SELECT count(*) AS total FROM scoped) n LEFT JOIN selected s ON true
             LEFT JOIN event_content e ON e.source_id = s.source_id
             LEFT JOIN event_translation t ON t.event_id = e.source_id AND t.locale = ?
             ORDER BY s.starts_at, s.source_id",
            [...$params, $size, ($page - 1) * $size, $locale],
        );
        $items = [];
        foreach ($rows as $row) {
            if (null === $row['source_id']) {
                continue;
            }
            $items[] = self::event($row, $this->features->isAvailable($user, $row['source_id']));
        }
        return new ManagementEvents($items, ['page' => $page, 'pageSize' => $size, 'totalItems' => (int) $rows[0]['total']]);
    }

    public static function event(array $row, bool $occupancySummaryAvailable): array
    {
        $event = LockedEvent::fromRow($row, new \DateTimeImmutable($row['at']));
        $count = (int) $row['occupied'];
        $availability = Availability::calculate($event, $count);
        return [
            'eventId' => $event->sourceId, 'title' => $row['localized_title'],
            'startsAt' => $event->startsAt->format(DATE_ATOM),
            'endsAt' => null === $row['ends_at'] ? null : (new \DateTimeImmutable($row['ends_at']))->format(DATE_ATOM),
            'timezone' => $event->timezone, 'published' => $event->published, 'capacity' => $event->capacity,
            'occupiedSeats' => $count,
            'availability' => [...get_object_vars($availability), 'calculatedAt' => $event->now->format(DATE_ATOM)],
            'warning' => $event->hasCapacityConflict($count)
                ? ['code' => 'capacity_conflict', 'capacity' => $event->capacity, 'occupiedSeats' => $count] : null,
            'features' => ['occupancySummaryAvailable' => $occupancySummaryAvailable],
        ];
    }
}
