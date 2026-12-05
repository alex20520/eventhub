<?php

declare(strict_types=1);

namespace App\Identity\Repository;

use App\Identity\Entity\OrganizerAssignment;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<OrganizerAssignment> */
final class OrganizerAssignmentRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, OrganizerAssignment::class);
    }

    public function findByEventId(string $eventId): ?OrganizerAssignment
    {
        return $this->find($eventId);
    }

    /** null означает неизвестное событие; null в organizerUserId — административный маршрут после проверки роли. */
    public function canReadEvent(string $eventId, ?string $organizerUserId): ?bool
    {
        $allowed = $this->getEntityManager()->getConnection()->fetchOne(
            'SELECT CASE WHEN CAST(:user AS uuid) IS NULL OR EXISTS (
                SELECT 1 FROM organizer_assignment a JOIN identity_user u USING (organizer_source_id)
                WHERE a.event_id = e.source_id AND u.id = :user
            ) THEN 1 ELSE 0 END FROM event_content e WHERE e.source_id = :event',
            ['user' => $organizerUserId, 'event' => $eventId],
        );

        return false === $allowed ? null : 1 === (int) $allowed;
    }
}
