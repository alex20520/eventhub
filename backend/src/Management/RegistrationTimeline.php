<?php

declare(strict_types=1);

namespace App\Management;

use App\Identity\Participant;
use App\Registration\DTO\Output\MyRegistrationItemOutputDTO;
use App\Registration\ReadRegistrationActions;
use App\Registration\Repository\MyRegistrationRepository;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;

final readonly class RegistrationTimeline
{
    public function __construct(
        private Connection $db,
        private MyRegistrationRepository $seats,
        private ReadRegistrationActions $actions,
    ) {}

    public function exists(string $id): bool
    {
        return 1 === preg_match('/\A[0-9a-f]{8}-(?:[0-9a-f]{4}-){3}[0-9a-f]{12}\z/i', $id)
            && null !== $this->seats->findSeat($id);
    }

    public function page(Participant $admin, string $id, string $locale, int $page, int $size): ?RegistrationHistoryPage
    {
        $seat = $this->seats->detailsProjectionSql($locale);
        $row = $this->db->fetchAssociative(<<<SQL
            WITH seat_snapshot AS ($seat), shares AS (SELECT * FROM payment_breakdown WHERE registration_id = :registrationId),
            facts(kind, source_id, at, operation_id, previous, status, actor, captured, received, amount, reason) AS (
                SELECT 'registration', h.id::text, coalesce(c.cancelled_at,h.occurred_at), coalesce(c.cancellation_id,h.registration_id),
                    h.from_status, h.to_status, h.actor_id, NULL::timestamptz, NULL::timestamptz, NULL::text, c.refund_window
                FROM registration_history h LEFT JOIN registration_cancellation c
                    ON c.registration_id=h.registration_id AND h.to_status='cancelled'
                WHERE h.registration_id=:registrationId
                UNION ALL
                SELECT 'payment', h.id::text, h.occurred_at, p.id, h.from_status, h.to_status, NULL,
                    CASE WHEN h.to_status='succeeded' THEN p.captured_at END,
                    CASE WHEN h.to_status IN ('succeeded','failed','expired') THEN (
                        SELECT min(w.received_at) FROM payment_webhook w
                        WHERE w.payment_id=p.id AND w.gateway_payment_id=p.gateway_payment_id
                            AND w.processing_status='processed'
                            AND ((h.to_status='succeeded' AND w.event_type='payment.succeeded'
                                    AND w.result NOT IN ('captured_at_conflict', 'hold_snapshot_conflict'))
                                OR (h.to_status IN ('failed','expired') AND w.event_type='payment.canceled'
                                    AND w.result IN ('offer_released', 'attempt_already_canceled')))
                    ) END, s.price_amount_minor::text, NULL
                FROM shares s JOIN payment p ON p.id=s.payment_id
                JOIN financial_status_history h ON h.payment_id=p.id
                UNION ALL
                SELECT 'refund', h.id::text, h.occurred_at, r.id, h.from_status, h.to_status, NULL,
                    r.captured_at, CASE WHEN h.to_status='succeeded' THEN (
                        SELECT min(w.received_at) FROM payment_webhook w
                        WHERE w.gateway_refund_id=r.gateway_refund_id AND w.event_type='refund.succeeded'
                            AND w.payment_id=r.payment_id AND w.processing_status='processed'
                            AND w.result IN ('refund_succeeded_applied', 'refund_already_succeeded')
                    ) END, (CASE WHEN r.scope='payment' THEN s.price_amount_minor ELSE r.amount_minor END)::text, r.reason
                FROM shares s JOIN refund r ON r.payment_id=s.payment_id AND (r.scope='payment' OR r.registration_id=s.registration_id)
                JOIN financial_status_history h ON h.refund_id=r.id
            ), timeline AS (
                SELECT kind, kind || ':' || source_id AS "historyId", at AS "occurredAt", operation_id AS "operationId",
                    previous AS "fromStatus", status AS "toStatus", actor AS "actorId", captured AS "capturedAt",
                    received AS "receivedAt", amount AS "amountMinor", reason FROM facts
            )
            SELECT seat_snapshot.*, (SELECT count(*) FROM timeline) AS total,
                (SELECT coalesce(jsonb_agg(t ORDER BY t."occurredAt", t."historyId"), '[]'::jsonb)
                 FROM (SELECT * FROM timeline ORDER BY "occurredAt", "historyId" LIMIT :size OFFSET :offset) t) AS facts
            FROM seat_snapshot
            SQL,
            ['owner' => $admin->id, 'registrationId' => $id, 'size' => $size, 'offset' => ($page - 1) * $size],
            ['size' => ParameterType::INTEGER, 'offset' => ParameterType::INTEGER],
        );
        if (false === $row) {
            return null;
        }
        $facts = json_decode($row['facts'], true, flags: JSON_THROW_ON_ERROR);
        foreach ($facts as &$fact) {
            foreach (['occurredAt', 'capturedAt', 'receivedAt'] as $field) {
                if (null !== $fact[$field]) {
                    $fact[$field] = (new \DateTimeImmutable($fact[$field]))->format('Y-m-d\TH:i:s.uP');
                }
            }
        }
        unset($fact);

        return new RegistrationHistoryPage(
            MyRegistrationItemOutputDTO::fromRow($this->actions->enrich([$row])[0]),
            $facts,
            ['page' => $page, 'pageSize' => $size, 'totalItems' => (int) $row['total']],
        );
    }
}
