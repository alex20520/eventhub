<?php

declare(strict_types=1);

namespace App\Event;

use App\Event\Integration\Bitrix\BitrixEventSource;
use App\Event\Repository\EventRepository;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;

final readonly class SyncEvents
{
    public function __construct(
        private BitrixEventSource $source,
        private EventRepository $events,
        private EntityManagerInterface $entityManager,
        private ManagerRegistry $doctrine,
    ) {
    }

    public function sync(): int
    {
        // Fetch and validate the complete snapshot before acquiring database locks.
        $events = $this->source->fetchEvents();

        // Preserve the source's last occurrence of each ID and acquire locks in a stable order.
        $bySourceId = [];
        foreach ($events as $event) {
            $bySourceId[$event->sourceId] = $event;
        }
        ksort($bySourceId, SORT_STRING);

        for ($attempt = 0; ; ++$attempt) {
            try {
                $this->entityManager->wrapInTransaction(function () use ($bySourceId): void {
                    foreach ($bySourceId as $event) {
                        $this->events->save($event);
                    }
                });

                return count($events);
            } catch (\Throwable $exception) {
                // Failed ORM transactions close the manager; discard its in-memory changes.
                $this->doctrine->resetManager();
                // Two imports can both observe a new ID before either INSERT commits.
                // Retry the complete validated batch once against the winning row.
                if ($exception instanceof UniqueConstraintViolationException && 0 === $attempt) {
                    continue;
                }

                throw $exception;
            }
        }
    }
}
