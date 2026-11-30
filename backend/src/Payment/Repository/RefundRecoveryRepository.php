<?php

declare(strict_types=1);

namespace App\Payment\Repository;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;

final readonly class RefundRecoveryRepository
{
    private const string SELECT = "SELECT r.id::text AS id, r.payment_id::text AS payment_id, p.status AS payment_status,
                    p.gateway_payment_id, p.amount_minor::text AS payment_amount_minor, p.currency AS payment_currency,
                    r.amount_minor::text AS amount_minor, r.currency, r.idempotency_key,
                    encode(r.request_body, 'hex') AS request_body_hex,
                    r.gateway_refund_id, r.status
             FROM refund r JOIN payment p ON p.id = r.payment_id ";

    public function __construct(private Connection $connection)
    {
    }

    /**
     * @return list<string>
     */
    public function unsettledRefundIds(int $limit): array
    {
        if ($limit < 1) {
            throw new \InvalidArgumentException('A refund batch is at least one intent.');
        }

        return array_map(
            static fn (mixed $id): string => (string) $id,
            $this->connection->fetchFirstColumn(
                "SELECT id::text FROM refund
                 WHERE status IN ('reserved', 'uncertain')
                 ORDER BY updated_at, id
                 LIMIT ?",
                [$limit],
                [ParameterType::INTEGER],
            ),
        );
    }

    /**
     * @return array{id: string, payment_id: string, payment_status: string, gateway_payment_id: ?string,
     *               payment_amount_minor: int, payment_currency: string, amount_minor: int, currency: string,
     *               idempotency_key: string, request_body: string, gateway_refund_id: ?string, status: string}|null
     */
    public function refund(string $refundId): ?array
    {
        $row = $this->connection->fetchAssociative(self::SELECT.'WHERE r.id = ?', [$refundId]);

        return false === $row ? null : $this->snapshot($row);
    }

    /**
     * Сохранённая операция возврата по её внешнему `refund.id`.
     *
     * Пока исполнитель возвратов не восстановил ID, строка здесь не находится:
     * две операции равной суммы одного платежа различаются только им.
     *
     * @return array{id: string, payment_id: string, payment_status: string, gateway_payment_id: ?string,
     *               payment_amount_minor: int, payment_currency: string, amount_minor: int, currency: string,
     *               idempotency_key: string, request_body: string, gateway_refund_id: ?string, status: string}|null
     */
    public function byGatewayRefundId(string $gatewayRefundId): ?array
    {
        $row = $this->connection->fetchAssociative(self::SELECT.'WHERE r.gateway_refund_id = ?', [$gatewayRefundId]);

        return false === $row ? null : $this->snapshot($row);
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return array{id: string, payment_id: string, payment_status: string, gateway_payment_id: ?string,
     *               payment_amount_minor: int, payment_currency: string, amount_minor: int, currency: string,
     *               idempotency_key: string, request_body: string, gateway_refund_id: ?string, status: string}
     */
    private function snapshot(array $row): array
    {
        $requestBody = hex2bin((string) $row['request_body_hex']);
        if (false === $requestBody) {
            throw new \LogicException('The stored refund request body is not readable.');
        }

        return [
            'id' => (string) $row['id'],
            'payment_id' => (string) $row['payment_id'],
            'payment_status' => (string) $row['payment_status'],
            'gateway_payment_id' => null === $row['gateway_payment_id'] ? null : (string) $row['gateway_payment_id'],
            'payment_amount_minor' => (int) $row['payment_amount_minor'],
            'payment_currency' => (string) $row['payment_currency'],
            'amount_minor' => (int) $row['amount_minor'],
            'currency' => (string) $row['currency'],
            'idempotency_key' => (string) $row['idempotency_key'],
            'request_body' => $requestBody,
            'gateway_refund_id' => null === $row['gateway_refund_id'] ? null : (string) $row['gateway_refund_id'],
            'status' => (string) $row['status'],
        ];
    }

    public function hasOtherUnsettledRefunds(string $paymentId, string $refundId): bool
    {
        return false !== $this->connection->fetchOne(
            "SELECT 1 FROM refund
             WHERE payment_id = ? AND id <> ? AND status IN ('reserved', 'uncertain')
             LIMIT 1",
            [$paymentId, $refundId],
        );
    }
}
