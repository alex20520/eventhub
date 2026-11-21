<?php

declare(strict_types=1);

namespace App\Event\Repository;

use App\Event\Entity\Event;
use App\Event\EventContent;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\LockMode;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<Event> */
final class EventRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Event::class);
    }

    public function findBySourceId(string $sourceId): ?EventContent
    {
        return $this->find($sourceId)?->toContent();
    }

    /**
     * Load the event and take a PostgreSQL write lock on its row. Must run in
     * an active transaction; the same lock is used by registration flows.
     */
    public function lockBySourceId(string $sourceId): ?Event
    {
        if (!$this->getEntityManager()->getConnection()->isTransactionActive()) {
            throw new \LogicException('Event imports must run in a transaction');
        }

        return $this->find($sourceId, LockMode::PESSIMISTIC_WRITE);
    }
}
