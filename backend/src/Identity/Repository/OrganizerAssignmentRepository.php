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
}
