<?php

declare(strict_types=1);

namespace App\Payment\Repository;

use Doctrine\DBAL\Connection;

final readonly class CancellationRefundRepository
{
    public function __construct(private Connection $connection)
    {
    }

    /** @return list<array<string, mixed>> */
    public function forSeat(string $registrationId): array
    {
        // Полный возврат платежа показывается только в пределах доли этого
        // места: суммы соседних участников и данные шлюза сюда не попадают.
        return $this->connection->fetchAllAssociative(
            <<<'SQL'
            SELECT f.id::text AS refund_id, f.payment_id::text AS payment_id,
                f.status, f.reason, f.currency,
                CASE WHEN f.scope = 'payment' THEN b.price_amount_minor
                    ELSE f.amount_minor END::text AS amount_minor
            FROM payment_breakdown b
            JOIN refund f ON f.payment_id = b.payment_id
                AND (f.registration_id = b.registration_id OR f.scope = 'payment')
            WHERE b.registration_id = ?
            ORDER BY f.created_at, f.id
            SQL,
            [$registrationId],
        );
    }
}
