<?php

declare(strict_types=1);

namespace App\Event\Integration\Bitrix;

use Doctrine\DBAL\Connection;

final readonly class ImportJobQueue
{
    public function __construct(private Connection $connection) {}

    public function enqueue(ContentNotification $notification): bool
    {
        $this->connection->executeStatement(
            'INSERT INTO bitrix_import_job (event_id, source_id) VALUES (?, ?) ON CONFLICT (event_id) DO NOTHING',
            [$notification->eventId, $notification->sourceId],
        );

        return $notification->sourceId === $this->connection->fetchOne(
            'SELECT source_id FROM bitrix_import_job WHERE event_id = ?',
            [$notification->eventId],
        );
    }

    /** @return array{event_id: string, source_id: string, attempts: int}|false */
    public function claim(): array|false
    {
        return $this->connection->fetchAssociative(
            "UPDATE bitrix_import_job AS job
             SET attempts = job.attempts + 1, lease_expires_at = CURRENT_TIMESTAMP + INTERVAL '60 seconds'
             FROM (
                 SELECT event_id FROM bitrix_import_job
                 WHERE completed_at IS NULL AND available_at <= CURRENT_TIMESTAMP
                   AND (lease_expires_at IS NULL OR lease_expires_at <= CURRENT_TIMESTAMP)
                 ORDER BY available_at, event_id
                 LIMIT 1 FOR UPDATE SKIP LOCKED
             ) AS ready
             WHERE job.event_id = ready.event_id
             RETURNING job.event_id, job.source_id, job.attempts",
        );
    }

    public function complete(string $eventId, int $attempt): void
    {
        $this->connection->executeStatement(
            'UPDATE bitrix_import_job SET completed_at = CURRENT_TIMESTAMP, lease_expires_at = NULL, last_error = NULL
             WHERE event_id = ? AND attempts = ? AND completed_at IS NULL',
            [$eventId, $attempt],
        );
    }

    public function retry(string $eventId, int $attempt, string $error): void
    {
        $delay = min(300, 5 * (2 ** min($attempt - 1, 6)));
        $this->connection->executeStatement(
            "UPDATE bitrix_import_job
             SET available_at = CURRENT_TIMESTAMP + (? * INTERVAL '1 second'), lease_expires_at = NULL, last_error = ?
             WHERE event_id = ? AND attempts = ? AND completed_at IS NULL",
            [$delay, $error, $eventId, $attempt],
        );
    }
}
