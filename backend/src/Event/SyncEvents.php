<?php

declare(strict_types=1);

namespace App\Event;

use App\Event\Integration\Bitrix\BitrixEventSource;
use App\Event\Integration\Bitrix\EventData;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Atomic batch import: fetches the full snapshot list once, then applies every
 * event in a single transaction ordered by sourceId. Invalid snapshots never
 * stop valid ones; a unique-violation race is retried exactly once after
 * resetting the manager.
 *
 * On any failure the transaction level owned by this import is rolled back and
 * the entity manager is reset, so the next import in the same process starts
 * clean. A caller that already ran sync() inside its own transaction keeps
 * that transaction: only the savepoint opened by this import is released.
 */
final class SyncEvents
{
    private BitrixEventSource $source;
    private ImportEvent $importEvent;
    private EntityManagerInterface $entityManager;

    public function __construct(
        BitrixEventSource $source,
        ImportEvent $importEvent,
        EntityManagerInterface $entityManager,
    ) {
        $this->source = $source;
        $this->importEvent = $importEvent;
        $this->entityManager = $entityManager;
    }

    public function sync(): SyncResult
    {
        [$keyed, $orphans] = $this->fetchAndDeduplicate();

        return $this->applySnapshots(array_merge(array_values($keyed), $orphans));
    }

    public function syncOne(string $sourceId): SyncResult
    {
        $connection = $this->entityManager->getConnection();
        $connection->executeQuery('SELECT pg_advisory_lock(hashtextextended(CAST(? AS text), 20261122))', [$sourceId]);
        try {
            $items = $this->source->fetchSnapshots($sourceId);
            if (1 !== count($items) || !is_array($items[0]) || $sourceId !== ($items[0]['sourceId'] ?? null)) {
                throw new \UnexpectedValueException('Missing or mismatched event snapshot');
            }

            return $this->applySnapshots($items);
        } finally {
            // Release on the original session even if a failed flush replaced the manager.
            $connection->executeQuery('SELECT pg_advisory_unlock(hashtextextended(CAST(? AS text), 20261122))', [$sourceId]);
            if (!$connection->isTransactionActive()) {
                $this->entityManager->clear();
            }
        }
    }

    public function reconcile(): SyncResult
    {
        $known = $this->entityManager->getConnection()->fetchFirstColumn('SELECT source_id FROM event_content ORDER BY source_id');
        [$keyed, $orphans] = $this->fetchAndDeduplicate();
        $result = $this->applySnapshots(array_merge(array_values($keyed), $orphans));

        foreach (array_diff($known, array_keys($keyed)) as $sourceId) {
            try {
                $result = $result->merge($this->syncOne((string) $sourceId));
            } catch (\Exception) {
                $result = $result->add(ImportEvent::INVALID);
            }
        }

        if (!$this->entityManager->getConnection()->isTransactionActive()) {
            $this->entityManager->clear();
        }

        return $result;
    }

    /** @param list<array<string, mixed>> $items */
    private function applySnapshots(array $items): SyncResult
    {
        $sourceIds = [];
        foreach ($items as $item) {
            $sourceId = $item['sourceId'] ?? null;
            if (is_string($sourceId) && '' !== $sourceId) {
                $sourceIds[$sourceId] = $sourceId;
            }
        }
        // Acquire all batch locks before any writes and in the same order across batches.
        sort($sourceIds, SORT_STRING);

        for ($attempt = 0; ; ++$attempt) {
            $manager = $this->entityManager;
            $importEvent = $this->importEvent;
            $ownTransaction = false;

            try {
                $result = SyncResult::empty();
                // The row lock from apply() must outlive the flush, so the batch
                // runs in one explicit transaction that flush() commits. When a
                // caller already has a transaction open, DBAL opens a savepoint
                // instead, which is released by the matching commit/rollBack.
                $manager->beginTransaction();
                $ownTransaction = true;
                foreach ($sourceIds as $sourceId) {
                    $manager->getConnection()->executeQuery('SELECT pg_advisory_xact_lock(hashtextextended(CAST(? AS text), 20261122))', [$sourceId]);
                }
                foreach ($items as $item) {
                    $result = $result->add($importEvent->apply($item));
                }
                $manager->flush();

                // A no-op flush returns without committing the open transaction.
                if ($manager->getConnection()->isTransactionActive()) {
                    $manager->getConnection()->commit();
                }

                return $result;
            } catch (\Throwable $exception) {
                // Release only the transaction level this import opened; an outer
                // caller transaction (if any) stays active and intact.
                if ($ownTransaction && $this->entityManager->getConnection()->isTransactionActive()) {
                    $this->entityManager->getConnection()->rollBack();
                }

                if (!$exception instanceof UniqueConstraintViolationException || 1 <= $attempt) {
                    $this->resetManager($manager);

                    throw $exception;
                }

                // Two first imports raced on the same row. ORM 3 closes the
                // manager after a failed flush, so rebuild it on the same
                // connection and retry once against the committed rows.
                $this->resetManager($manager);
            }
        }
    }

    /** @return array{0: array<string, array<string, mixed>>, 1: list<array<string, mixed>>} */
    private function fetchAndDeduplicate(): array
    {
        $keyed = [];
        $orphans = [];
        foreach ($this->source->fetchSnapshots() as $item) {
            if (!is_array($item)) {
                continue;
            }
            $sourceId = $item['sourceId'] ?? null;
            if (!is_string($sourceId) || '' === $sourceId) {
                $orphans[] = $item;

                continue;
            }
            $previous = $keyed[$sourceId] ?? null;
            if (null === $previous) {
                $keyed[$sourceId] = $item;

                continue;
            }
            // A repeated sourceId keeps the highest version regardless of the
            // order inside the package; an equal version is a pure duplicate.
            $newVersion = EventData::integerOrNull($item['sourceVersion'] ?? null);
            $previousVersion = EventData::integerOrNull($previous['sourceVersion'] ?? null);
            if (null !== $newVersion && (null === $previousVersion || $newVersion > $previousVersion)) {
                $keyed[$sourceId] = $item;
            }
        }
        ksort($keyed);

        return [$keyed, $orphans];
    }

    private function resetManager(EntityManagerInterface $manager): void
    {
        // ORM 3 closes the manager after a failed flush; rebuild it on the same
        // connection so the next import in this process works. ImportEvent must
        // be rebuilt with it: it resolves rows through its own manager, so a
        // stale container repository could hydrate into a dead unit of work.
        // withEntityManager() keeps its collaborators, so the reschedule notice
        // producer (and the configured EmailQueue behind it) survives the reset.
        $this->entityManager = new EntityManager($manager->getConnection(), $manager->getConfiguration());
        $this->importEvent = $this->importEvent->withEntityManager($this->entityManager);
    }
}
