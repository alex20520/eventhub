<?php

declare(strict_types=1);

namespace App\Payment\Repository;

use Doctrine\DBAL\Connection;

/**
 * Reads around a group and its payment attempts, so the use case can take the
 * shared event row lock and then work with one consistent composition.
 */
final readonly class PaymentRepository
{
    public function __construct(private Connection $connection)
    {
    }

    /** @return array{id: string, event_id: string, created_by: string, hold_expires_at: ?string, payment_version: int}|null */
    public function group(string $groupId): ?array
    {
        $row = $this->connection->fetchAssociative(
            'SELECT id::text AS id, event_id, created_by, hold_expires_at::text AS hold_expires_at, payment_version
             FROM registration_group WHERE id = ?',
            [$groupId],
        );

        return false === $row ? null : $row;
    }

    public function hasAccountedSuccess(string $groupId): bool
    {
        return false !== $this->connection->fetchOne(
            'SELECT 1 FROM payment WHERE group_id = ? AND accounted_at IS NOT NULL LIMIT 1',
            [$groupId],
        );
    }

    public function offeredAttemptId(string $groupId, int $paymentVersion): ?string
    {
        $id = $this->connection->fetchOne(
            'SELECT id::text FROM payment WHERE group_id = ? AND payment_version = ? AND offered LIMIT 1',
            [$groupId, $paymentVersion],
        );

        return false === $id ? null : (string) $id;
    }

    public function nextAttemptNumber(string $groupId): int
    {
        return 1 + (int) $this->connection->fetchOne(
            'SELECT COALESCE(MAX(attempt_number), 0) FROM payment WHERE group_id = ?',
            [$groupId],
        );
    }

    /** @return array{group_id: string, event_id: string}|null */
    public function attemptContext(string $paymentId): ?array
    {
        $row = $this->connection->fetchAssociative(
            'SELECT p.group_id::text AS group_id, g.event_id
             FROM payment p JOIN registration_group g ON g.id = p.group_id
             WHERE p.id = ?',
            [$paymentId],
        );

        return false === $row ? null : $row;
    }

    public function attemptBelongsToGroup(string $paymentId, string $groupId): bool
    {
        return false !== $this->connection->fetchOne(
            'SELECT 1 FROM payment WHERE id = ? AND group_id = ?',
            [$paymentId, $groupId],
        );
    }
}
