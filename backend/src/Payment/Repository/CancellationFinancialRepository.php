<?php

declare(strict_types=1);

namespace App\Payment\Repository;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;

/** Финансовые факты только запрошенных мест, без сумм группы и данных шлюза. */
final readonly class CancellationFinancialRepository
{
    public function __construct(private Connection $connection)
    {
    }

    /** @param list<string> $ids
     *  @return list<array<string, mixed>>
     */
    public function forSeats(array $ids): array
    {
        if ([] === $ids) {
            return [];
        }

        return $this->connection->fetchAllAssociative(
            self::projectionSql().' WHERE r.id IN (?)',
            [$ids], [ArrayParameterType::STRING],
        );
    }

    /** Общая проекция для отдельного чтения и единого снимка персонального GET. */
    public static function projectionSql(): string
    {
        return <<<'SQL'
            SELECT c.cancellation_id, c.actor_id, c.cancelled_at, c.starts_at_at_cancellation, c.event_source_version, c.refund_window,
                r.id AS registration_id, r.group_id, r.price_amount_minor,
                COALESCE((
                    SELECT jsonb_agg(jsonb_build_object(
                        'payment_id', p.id, 'status', p.status,
                        'amount_minor', b.price_amount_minor::text, 'currency', p.currency,
                        'captured_at', p.captured_at, 'accounted_at', p.accounted_at,
                        'review_status', p.review_status,
                        'signed_success_received_at', (SELECT min(w.received_at) FROM payment_webhook w
                            WHERE w.event_type = 'payment.succeeded'
                                AND (w.payment_id = p.id OR (w.payment_id IS NULL
                                    AND w.gateway_payment_id = p.gateway_payment_id))),
                        'signed_success', EXISTS (SELECT 1 FROM payment_webhook w
                            WHERE w.event_type = 'payment.succeeded'
                                AND (w.payment_id = p.id OR (w.payment_id IS NULL
                                    AND w.gateway_payment_id = p.gateway_payment_id)))
                    ) ORDER BY p.attempt_number)
                    FROM payment_breakdown b JOIN payment p ON p.id = b.payment_id
                    WHERE b.registration_id = r.id
                ), '[]'::jsonb)::text AS payments,
                COALESCE((
                    SELECT jsonb_agg(jsonb_build_object(
                        'refund_id', f.id, 'payment_id', f.payment_id,
                        'status', f.status, 'reason', f.reason, 'currency', f.currency,
                        'amount_minor', (CASE WHEN f.scope = 'payment'
                            THEN b.price_amount_minor ELSE f.amount_minor END)::text
                    ) ORDER BY f.created_at, f.id)
                    FROM payment_breakdown b JOIN refund f ON f.payment_id = b.payment_id
                        AND (f.registration_id = b.registration_id OR f.scope = 'payment')
                    WHERE b.registration_id = r.id
                ), '[]'::jsonb)::text AS refunds
            FROM registration r
            LEFT JOIN registration_cancellation c ON c.registration_id = r.id
            SQL;
    }
}
