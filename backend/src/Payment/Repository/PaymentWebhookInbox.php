<?php

declare(strict_types=1);

namespace App\Payment\Repository;

use App\Payment\PaymentWebhookEventType;
use App\Payment\PaymentWebhookReceipt;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;

/**
 * The durable notification inbox and the attempt facts ingestion compares to.
 *
 * One statement stores an accepted notification together with the exact bytes
 * that were signed, so the acknowledgement is only sent after the row is
 * committed. The unique notification id is the idempotency key: a concurrent or
 * repeated delivery inserts nothing and is compared with the accepted bytes,
 * which are never rewritten. The application step reads the accepted row again,
 * locks it after the event row and the attempt, and records one short, stable
 * result: processed, kept pending for a later rule, or failed.
 */
final readonly class PaymentWebhookInbox
{
    public function __construct(private Connection $connection)
    {
    }

    /**
     * Следующее уведомление, которое воркер может применить.
     *
     * Свежие доставки идут первыми. Отложенные, причину которых вызывающий уже
     * умеет разрешать, выбираются по времени последней попытки: каждая получает
     * свой ход, и долгое ожидание одной строки не задерживает остальные. Чужие
     * deferral ждут дальше. Ожидание результата возврата выбирается только после
     * того, как сохранённая строка возврата получила внешний `refund.id`.
     *
     * @param list<string> $reprocessableDeferrals причины, которые вызывающий уже умеет разрешать
     * @param string|null  $awaitingRefundId       причина ожидания внешнего `refund.id`
     *
     * @return array{id: string, gateway_event_id: string, event_type: string, payment_id: ?string, gateway_payment_id: string, gateway_refund_id: ?string, raw_body_hex: string, received_at: string}|null
     */
    public function nextPending(array $reprocessableDeferrals, ?string $awaitingRefundId = null): ?array
    {
        $waiting = array_map(static fn (string $reason): string => 'deferred:'.$reason, $reprocessableDeferrals);
        $sql = "SELECT w.id::text AS id, w.gateway_event_id, w.event_type, w.payment_id::text AS payment_id,
                    w.gateway_payment_id, w.gateway_refund_id, encode(w.raw_body, 'hex') AS raw_body_hex,
                    w.received_at::text AS received_at
             FROM payment_webhook w
             WHERE w.processing_status = 'received'
               AND (w.result IS NULL OR w.result IN (:reprocessable))";
        $parameters = ['reprocessable' => $waiting];
        $types = ['reprocessable' => ArrayParameterType::STRING];
        if (null !== $awaitingRefundId) {
            $sql .= "
               AND (w.event_type <> 'refund.succeeded'
                    OR w.result IS DISTINCT FROM :awaiting
                    OR EXISTS (SELECT 1 FROM refund r WHERE r.gateway_refund_id = w.gateway_refund_id))";
            $parameters['awaiting'] = 'deferred:'.$awaitingRefundId;
            $types['awaiting'] = ParameterType::STRING;
        }
        $row = $this->connection->fetchAssociative(
            // Строка без отметки считается проверенной при доставке: иначе
            // NULLS LAST отодвинул бы её в конец навсегда.
            $sql.' ORDER BY (w.result IS NOT NULL), COALESCE(w.deferred_at, w.received_at), w.received_at, w.id LIMIT 1',
            $parameters,
            $types,
        );

        return false === $row ? null : $this->applicationRow($row);
    }

    /**
     * Locks one accepted notification for the application transaction.
     *
     * The row is locked after the shared event row and the payment attempt, so
     * every path keeps the same order: event, then attempt, then notification.
     * The caller re-reads `processing_status` and `result` from this row, which
     * is how a concurrent worker that already applied the delivery is noticed
     * instead of applying it twice.
     *
     * @return array{id: string, gateway_event_id: string, event_type: string, payment_id: ?string, gateway_payment_id: string, gateway_refund_id: ?string, raw_body_hex: string, received_at: string, processing_status: string, result: ?string}|null
     */
    public function lockForApplication(string $id): ?array
    {
        $row = $this->connection->fetchAssociative(
            "SELECT id::text AS id, gateway_event_id, event_type, payment_id::text AS payment_id,
                    gateway_payment_id, gateway_refund_id, encode(raw_body, 'hex') AS raw_body_hex,
                    received_at::text AS received_at, processing_status, result
             FROM payment_webhook
             WHERE id = ?
             FOR UPDATE",
            [$id],
        );

        if (false === $row) {
            return null;
        }

        return $this->applicationRow($row) + [
            'processing_status' => (string) $row['processing_status'],
            'result' => null === $row['result'] ? null : (string) $row['result'],
        ];
    }

    /**
     * Records one applied or intentionally ignored result.
     *
     * The stored result is a short stable code, never the signed body, the
     * signature or participant data, so the inbox stays a safe diagnostic. It
     * is written in the same transaction as the money and seat transition.
     */
    public function markProcessed(string $id, string $result): void
    {
        $this->connection->executeStatement(
            "UPDATE payment_webhook
             SET processing_status = 'processed', result = ?, last_error = NULL, processed_at = CURRENT_TIMESTAMP
             WHERE id = ? AND processing_status = 'received'",
            [mb_substr($result, 0, 500), $id],
        );
    }

    /**
     * Сохраняет ожидание и момент проверки, чтобы строка получила следующий ход
     * после остальных отложенных уведомлений.
     */
    public function markDeferred(string $id, string $reason): void
    {
        $this->connection->executeStatement(
            "UPDATE payment_webhook
             SET result = ?, last_error = NULL, deferred_at = clock_timestamp()
             WHERE id = ? AND processing_status = 'received'",
            [mb_substr('deferred:'.$reason, 0, 500), $id],
        );
    }

    /**
     * Reports a notification that could not be applied at all.
     *
     * Only a stable reason code is stored, so a database error message with
     * statement values never reaches the inbox. The row is not deleted and no
     * money, seat or email transition survives the rolled-back attempt.
     */
    public function markFailed(string $id, string $reason): void
    {
        $this->connection->executeStatement(
            "UPDATE payment_webhook
             SET processing_status = 'failed', last_error = ?, processed_at = CURRENT_TIMESTAMP
             WHERE id = ? AND processing_status = 'received'",
            [mb_substr($reason, 0, 500), $id],
        );
    }

    /** Associates an early notification with the attempt it was verified against. */
    public function associateAttempt(string $id, string $paymentId): void
    {
        $this->connection->executeStatement(
            'UPDATE payment_webhook SET payment_id = ? WHERE id = ? AND payment_id IS NULL',
            [$paymentId, $id],
        );
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return array{id: string, gateway_event_id: string, event_type: string, payment_id: ?string, gateway_payment_id: string, gateway_refund_id: ?string, raw_body_hex: string, received_at: string}
     */
    private function applicationRow(array $row): array
    {
        return [
            'id' => (string) $row['id'],
            'gateway_event_id' => (string) $row['gateway_event_id'],
            'event_type' => (string) $row['event_type'],
            'payment_id' => null === $row['payment_id'] ? null : (string) $row['payment_id'],
            'gateway_payment_id' => (string) $row['gateway_payment_id'],
            'gateway_refund_id' => null === $row['gateway_refund_id'] ? null : (string) $row['gateway_refund_id'],
            'raw_body_hex' => (string) $row['raw_body_hex'],
            'received_at' => (string) $row['received_at'],
        ];
    }

    /**
     * The local attempt a signed notification points at through its metadata.
     *
     * @return array{id: string, group_id: string, payment_version: int, amount_minor: int, currency: string, gateway_payment_id: ?string}|null
     */
    public function attempt(string $paymentId): ?array
    {
        $row = $this->connection->fetchAssociative(
            'SELECT id::text AS id, group_id::text AS group_id, payment_version, amount_minor::text AS amount_minor,
                    currency, gateway_payment_id
             FROM payment WHERE id = ?',
            [$paymentId],
        );

        return false === $row ? null : $this->attemptRow($row);
    }

    /**
     * The attempt already linked to a known external payment, if any.
     *
     * @return array{id: string, group_id: string, payment_version: int, amount_minor: int, currency: string, gateway_payment_id: ?string}|null
     */
    public function attemptByGatewayPaymentId(string $gatewayPaymentId): ?array
    {
        $row = $this->connection->fetchAssociative(
            'SELECT id::text AS id, group_id::text AS group_id, payment_version, amount_minor::text AS amount_minor,
                    currency, gateway_payment_id
             FROM payment WHERE gateway_payment_id = ?',
            [$gatewayPaymentId],
        );

        return false === $row ? null : $this->attemptRow($row);
    }

    /**
     * Reports what an already accepted notification id means for this delivery.
     *
     * A repeat is answered from the accepted row alone: the exact bytes decide
     * between "the same work again" and a contradiction, and neither path
     * needs the attempt or rewrites anything.
     *
     * @return PaymentWebhookReceipt|null null when the id is not accepted yet
     */
    public function existing(string $gatewayEventId, string $rawBody): ?PaymentWebhookReceipt
    {
        $acceptedRow = $this->acceptedRow($gatewayEventId);

        return null === $acceptedRow ? null : $this->compare($acceptedRow, $rawBody);
    }

    /**
     * Stores one validated notification and reports what the delivery meant.
     *
     * The exact bytes are written as bytes, and the same bytes are hashed, so a
     * later delivery can be compared without re-encoding a signed document. An
     * already accepted notification id is never updated: a concurrent delivery
     * that lost the insert is compared with the accepted row instead.
     */
    public function store(
        PaymentWebhookEventType $eventType,
        string $gatewayEventId,
        string $gatewayPaymentId,
        ?string $gatewayRefundId,
        string $rawBody,
        ?string $paymentId,
    ): PaymentWebhookReceipt {
        $accepted = $this->connection->fetchOne(
            "INSERT INTO payment_webhook (id, event_type, gateway_event_id, gateway_payment_id, gateway_refund_id,
                                          payload_hash, raw_body, payment_id, processing_status)
             VALUES (gen_random_uuid(), ?, ?, ?, ?, ?, decode(?, 'hex'), ?, 'received')
             ON CONFLICT (gateway_event_id) DO NOTHING
             RETURNING id::text",
            [$eventType->value, $gatewayEventId, $gatewayPaymentId, $gatewayRefundId, hash('sha256', $rawBody), bin2hex($rawBody), $paymentId],
        );
        if (false !== $accepted) {
            return PaymentWebhookReceipt::Stored;
        }

        $acceptedRow = $this->acceptedRow($gatewayEventId);
        if (null === $acceptedRow) {
            // The unique index that produced the conflict must expose the row.
            throw new \LogicException('The accepted notification of this delivery disappeared.');
        }

        return $this->compare($acceptedRow, $rawBody);
    }

    /**
     * @return array{payload_hash: string, raw_body_hex: string}|null
     */
    private function acceptedRow(string $gatewayEventId): ?array
    {
        $row = $this->connection->fetchAssociative(
            "SELECT payload_hash, encode(raw_body, 'hex') AS raw_body_hex
             FROM payment_webhook WHERE gateway_event_id = ?",
            [$gatewayEventId],
        );

        return false === $row ? null : ['payload_hash' => (string) $row['payload_hash'], 'raw_body_hex' => (string) $row['raw_body_hex']];
    }

    /** @param array{payload_hash: string, raw_body_hex: string} $acceptedRow */
    private function compare(array $acceptedRow, string $rawBody): PaymentWebhookReceipt
    {
        $identical = hash_equals($acceptedRow['payload_hash'], hash('sha256', $rawBody))
            && hash_equals($acceptedRow['raw_body_hex'], bin2hex($rawBody));

        return $identical ? PaymentWebhookReceipt::Duplicate : PaymentWebhookReceipt::Conflict;
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return array{id: string, group_id: string, payment_version: int, amount_minor: int, currency: string, gateway_payment_id: ?string}
     */
    private function attemptRow(array $row): array
    {
        return [
            'id' => (string) $row['id'],
            'group_id' => (string) $row['group_id'],
            'payment_version' => (int) $row['payment_version'],
            // BIGINT is read as a string; the snapshot is bounded by the parser
            // that created it, so the int64 conversion is exact.
            'amount_minor' => (int) $row['amount_minor'],
            'currency' => (string) $row['currency'],
            'gateway_payment_id' => null === $row['gateway_payment_id'] ? null : (string) $row['gateway_payment_id'],
        ];
    }
}
