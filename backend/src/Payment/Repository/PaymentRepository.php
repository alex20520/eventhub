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

    /**
     * Попытки группы по порядку номеров для одного решения.
     *
     * Флаг предложения не читается: снятие ссылки не меняет денег и не делает
     * результат сверки устаревшим.
     *
     * @return list<array{id: string, payment_version: int, status: string, gateway_payment_id: ?string}>
     */
    public function attemptFacts(string $groupId): array
    {
        $rows = $this->connection->fetchAllAssociative(
            'SELECT id::text AS id, payment_version, status, gateway_payment_id
             FROM payment WHERE group_id = ? ORDER BY attempt_number',
            [$groupId],
        );

        return array_map(static fn (array $row): array => [
            'id' => (string) $row['id'],
            'payment_version' => (int) $row['payment_version'],
            'status' => (string) $row['status'],
            'gateway_payment_id' => null === $row['gateway_payment_id'] ? null : (string) $row['gateway_payment_id'],
        ], $rows);
    }

    /**
     * Попытка группы, успех которой уже известен: сохранённый `succeeded` или
     * принятое подписанное уведомление об успехе, которое ещё ждёт применения.
     *
     * Пока такой факт есть, новая ссылка не предлагается, даже если оплата ещё
     * не учтена. Приоритет совпадает с выбором видимого факта в чтении статуса.
     */
    public function knownSuccessAttemptId(string $groupId): ?string
    {
        $id = $this->connection->fetchOne(
            "SELECT p.id::text FROM payment p
             WHERE p.group_id = ?
               AND (p.status = 'succeeded'
                   OR EXISTS (
                       SELECT 1 FROM payment_webhook w
                       WHERE w.event_type = 'payment.succeeded'
                         AND (w.payment_id = p.id
                             OR (w.payment_id IS NULL AND p.gateway_payment_id IS NOT NULL
                                 AND w.gateway_payment_id = p.gateway_payment_id))
                   ))
             ORDER BY p.attempt_number DESC
             LIMIT 1",
            [$groupId],
        );

        return false === $id ? null : (string) $id;
    }

    public function hasAccountedSuccess(string $groupId): bool
    {
        return false !== $this->connection->fetchOne(
            'SELECT 1 FROM payment WHERE group_id = ? AND accounted_at IS NOT NULL LIMIT 1',
            [$groupId],
        );
    }

    /** The attempt already counted for the group, if any. */
    public function accountedPaymentId(string $groupId): ?string
    {
        $id = $this->connection->fetchOne(
            'SELECT id::text FROM payment WHERE group_id = ? AND accounted_at IS NOT NULL LIMIT 1',
            [$groupId],
        );

        return false === $id ? null : (string) $id;
    }

    /**
     * Попытки группы с фактическими снимками списания для выбора единственного
     * учитываемого успеха. Порядок номеров разрешает равные времена списания.
     *
     * @return list<array{id: string, attempt_number: int, payment_version: int, status: string, gateway_payment_id: ?string, captured_at: ?string, accounted_at: ?string}>
     */
    public function competingAttempts(string $groupId): array
    {
        $rows = $this->connection->fetchAllAssociative(
            'SELECT id::text AS id, attempt_number, payment_version, status, gateway_payment_id,
                    captured_at::text AS captured_at, accounted_at::text AS accounted_at
             FROM payment WHERE group_id = ? ORDER BY attempt_number',
            [$groupId],
        );

        return array_map(static fn (array $row): array => [
            'id' => (string) $row['id'],
            'attempt_number' => (int) $row['attempt_number'],
            'payment_version' => (int) $row['payment_version'],
            'status' => (string) $row['status'],
            'gateway_payment_id' => null === $row['gateway_payment_id'] ? null : (string) $row['gateway_payment_id'],
            'captured_at' => null === $row['captured_at'] ? null : (string) $row['captured_at'],
            'accounted_at' => null === $row['accounted_at'] ? null : (string) $row['accounted_at'],
        ], $rows);
    }

    /** Текущий момент базы с микросекундами: граница достоверности внешней сверки. */
    public function clockNow(): \DateTimeImmutable
    {
        return new \DateTimeImmutable((string) $this->connection->fetchOne('SELECT clock_timestamp()::text'));
    }

    /**
     * @return list<array{registration_id: string, group_id: string, event_id: string, status: string, hold_expires_at: ?string, normalized_email: string, seat_amount_minor: int, seat_currency: ?string, snapshot_amount_minor: int}>
     */
    public function attemptSeats(string $paymentId): array
    {
        $rows = $this->connection->fetchAllAssociative(
            'SELECT r.id::text AS registration_id, r.group_id::text AS group_id, r.event_id, r.status,
                    r.hold_expires_at::text AS hold_expires_at, r.normalized_email,
                    r.price_amount_minor::text AS seat_amount_minor,
                    r.price_currency AS seat_currency, b.price_amount_minor::text AS snapshot_amount_minor
             FROM payment_breakdown b JOIN registration r ON r.id = b.registration_id
             WHERE b.payment_id = ?
             ORDER BY r.created_at, r.id',
            [$paymentId],
        );

        return array_map(static fn (array $row): array => [
            'registration_id' => (string) $row['registration_id'],
            'group_id' => (string) $row['group_id'],
            'event_id' => (string) $row['event_id'],
            'status' => (string) $row['status'],
            'hold_expires_at' => null === $row['hold_expires_at'] ? null : (string) $row['hold_expires_at'],
            'normalized_email' => (string) $row['normalized_email'],
            'seat_amount_minor' => (int) $row['seat_amount_minor'],
            'seat_currency' => null === $row['seat_currency'] ? null : (string) $row['seat_currency'],
            'snapshot_amount_minor' => (int) $row['snapshot_amount_minor'],
        ], $rows);
    }

    /**
     * Снимки отмены мест попытки для решения о возврате их долей.
     *
     * @return list<array{registration_id: string, cancelled_at: string, starts_at_at_cancellation: string}>
     */
    public function cancellationSnapshots(string $paymentId): array
    {
        $rows = $this->connection->fetchAllAssociative(
            "SELECT c.registration_id::text AS registration_id,
                    to_char(c.cancelled_at AT TIME ZONE 'UTC', 'YYYY-MM-DD\"T\"HH24:MI:SS.US\"Z\"') AS cancelled_at,
                    to_char(c.starts_at_at_cancellation AT TIME ZONE 'UTC', 'YYYY-MM-DD\"T\"HH24:MI:SS.US\"Z\"') AS starts_at_at_cancellation
             FROM payment_breakdown b JOIN registration_cancellation c ON c.registration_id = b.registration_id
             WHERE b.payment_id = ?
             ORDER BY c.registration_id",
            [$paymentId],
        );

        return array_map(static fn (array $row): array => [
            'registration_id' => (string) $row['registration_id'],
            'cancelled_at' => (string) $row['cancelled_at'],
            'starts_at_at_cancellation' => (string) $row['starts_at_at_cancellation'],
        ], $rows);
    }

    /**
     * The address the group summary is sent to: the author of the reservation.
     *
     * It is read from the same locked row set as the rest of the decision, so a
     * confirmation letter never needs a second lookup outside the transaction.
     */
    public function representativeEmail(string $groupId): ?string
    {
        $email = $this->connection->fetchOne(
            'SELECT u.normalized_email FROM registration_group g JOIN identity_user u ON u.id = g.created_by WHERE g.id = ?',
            [$groupId],
        );

        return false === $email ? null : (string) $email;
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

    /**
     * Блокирует строку попытки для записи, не меняя управляемую сущность.
     *
     * Блокировка берётся после строки мероприятия, поэтому решения по одному
     * платежу выстраиваются в общую очередь. Возвращает false, если попытки нет.
     */
    public function lockAttempt(string $paymentId): bool
    {
        return false !== $this->connection->fetchOne(
            'SELECT id FROM payment WHERE id = ? FOR UPDATE',
            [$paymentId],
        );
    }
}
