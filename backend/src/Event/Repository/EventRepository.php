<?php

declare(strict_types=1);

namespace App\Event\Repository;

use App\Event\EventContent;
use App\Event\Entity\Event;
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

    public function save(EventContent $event): void
    {
        $manager = $this->getEntityManager();
        if (!$manager->getConnection()->isTransactionActive()) {
            throw new \LogicException('Event imports must run in a transaction');
        }

        // PESSIMISTIC_WRITE refreshes managed entities and takes a PostgreSQL row lock.
        $entity = $this->find($event->sourceId, LockMode::PESSIMISTIC_WRITE);
        if (null === $entity) {
            $manager->persist(new Event($event));

            return;
        }

        $entity->updateContent($event);
    }
}
