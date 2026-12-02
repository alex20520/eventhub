<?php

declare(strict_types=1);

namespace App\Payment\Repository;

use Doctrine\DBAL\Connection;

/**
 * Read-only projection behind `getGroupPaymentStatus`.
 *
 * One SQL statement returns the whole answer of one read instant: the group's
 * current composition version and original hold, every seat with its stored
 * state, saved price and the state effective at that instant, the visible
 * payment fact, the actually offered attempt and the facts that decide whether
 * a payable link may be shown. A single statement keeps the version, the money
 * and the attempts coherent; there is no second query that could observe a
 * different version.
 *
 * The projection only reads. It takes no row lock, applies no expiry, changes no
 * seat, hold or lease, replays no stored POST, asks no gateway and never selects
 * the stored request body, the gateway idempotency key or inbox payloads.
 *
 * Two attempts are selected on purpose and they are not the same row:
 * - the *visible financial fact* follows the documented precedence below, so an
 *   authoritative accounted success, a recorded or received success still
 *   awaiting application, or an unresolved attempt cannot be hidden by a newer
 *   ordinary attempt while it keeps blocking a new charge;
 * - the *offer* is taken only from the attempt actually offered for the
 *   current composition version, and only while no blocking fact exists.
 * The visible fact is a presentation choice, not an accounting decision: this
 * read never picks the group's single counted payment (task 3.2) and writes
 * nothing.
 */
final readonly class PaymentStatusRepository
{
    public function __construct(private Connection $connection)
    {
    }

    /**
     * @return list<array<string, mixed>> one row per seat of the group, or an
     *                                   empty list when the group does not exist;
     *                                   group and attempt columns repeat on each row
     */
    public function groupStatus(string $groupId): array
    {
        return $this->connection->fetchAllAssociative(self::projectionSql(), [$groupId]);
    }

    /** SQL-выражения передаёт только код репозитория, не пользователь. */
    public static function projectionSql(string $groupId = '?', string $readAt = "date_trunc('second', clock_timestamp())"): string
    {
        return <<<SQL
            WITH payment_instant AS MATERIALIZED (
                SELECT $readAt AS read_at
            ),
            grp AS MATERIALIZED (
                SELECT g.id, g.event_id, g.created_by, g.payment_version, g.hold_expires_at
                FROM registration_group g
                WHERE g.id = $groupId
            ),
            seats AS MATERIALIZED (
                SELECT r.id::text AS registration_id,
                    r.status AS seat_status,
                    CASE WHEN r.status = 'pending_payment' AND r.hold_expires_at <= payment_instant.read_at
                        THEN 'expired' ELSE r.status END AS effective_status,
                    r.price_amount_minor::text AS seat_amount_minor,
                    r.price_currency AS seat_currency,
                    r.created_at AS seat_created_at
                FROM registration r
                JOIN grp ON r.group_id = grp.id
                CROSS JOIN payment_instant
            ),
            attempts AS MATERIALIZED (
                SELECT p.id::text AS payment_id,
                    p.payment_version,
                    p.attempt_number,
                    p.status,
                    p.amount_minor::text AS amount_minor,
                    p.currency,
                    p.hold_expires_at,
                    p.redirect_url,
                    p.created_at,
                    p.captured_at,
                    p.accounted_at,
                    p.review_status,
                    COALESCE((SELECT sum(r.amount_minor) FROM refund r
                              WHERE r.payment_id = p.id AND r.status = 'succeeded'), 0)::text AS refunded_amount_minor,
                    COALESCE((SELECT sum(r.amount_minor) FROM refund r
                              WHERE r.payment_id = p.id AND r.status IN ('reserved', 'uncertain')), 0)::text AS pending_refund_amount_minor,
                    (p.payment_version = grp.payment_version AND p.offered) AS is_offered_now,
                    (SELECT min(w.received_at) FROM payment_webhook w
                     WHERE w.event_type = 'payment.succeeded'
                       AND (w.payment_id = p.id
                           OR (w.payment_id IS NULL AND p.gateway_payment_id IS NOT NULL
                               AND w.gateway_payment_id = p.gateway_payment_id))) AS signed_success_at,
                    (p.accounted_at IS NOT NULL
                        OR p.status IN ('created', 'uncertain', 'succeeded')
                        OR EXISTS (
                            SELECT 1 FROM payment_webhook w
                            WHERE w.event_type = 'payment.succeeded'
                              AND (w.payment_id = p.id
                                  OR (w.payment_id IS NULL AND p.gateway_payment_id IS NOT NULL
                                      AND w.gateway_payment_id = p.gateway_payment_id))
                        )) AS blocks_offer
                FROM payment p
                JOIN grp ON p.group_id = grp.id
            ),
            -- The visible financial fact. An accounted attempt is authoritative
            -- and first; then a recorded or already received success that still
            -- awaits application; then an unresolved attempt. `created` counts
            -- as unresolved because the process may die after the gateway
            -- committed the POST and before the status became `uncertain`.
            -- Only then the offered attempt of the current version or the latest
            -- ordinary attempt is shown. A tie inside one class is broken by the
            -- attempt number for a stable answer; it decides nothing about money.
            selected AS MATERIALIZED (
                SELECT * FROM attempts
                ORDER BY (accounted_at IS NOT NULL) DESC,
                    (status = 'succeeded' OR signed_success_at IS NOT NULL) DESC,
                    (status IN ('created', 'uncertain')) DESC,
                    is_offered_now DESC,
                    attempt_number DESC
                LIMIT 1
            ),
            -- The only attempt a checkout may send the payer to: the offered
            -- attempt of the current composition version. The read shows its
            -- facts but never creates or recovers one.
            offered AS MATERIALIZED (
                SELECT * FROM attempts WHERE is_offered_now LIMIT 1
            ),
            money AS MATERIALIZED (
                SELECT COALESCE(sum(seat_amount_minor::numeric)
                        FILTER (WHERE effective_status IN ('pending_payment', 'confirmed')), 0)::text AS amount_minor,
                    min(seat_currency) AS currency,
                    count(*) FILTER (WHERE effective_status = 'pending_payment') AS pending_seats
                FROM seats
            ),
            blocking AS MATERIALIZED (
                SELECT count(*) FILTER (WHERE blocks_offer) AS blocked_attempts FROM attempts
            )
            SELECT grp.id::text AS group_id, grp.event_id, grp.created_by::text AS created_by,
                grp.payment_version, grp.hold_expires_at,
                (grp.hold_expires_at > payment_instant.read_at) AS hold_active,
                money.amount_minor, money.currency, money.pending_seats,
                seats.registration_id, seats.seat_status, seats.effective_status,
                seats.seat_amount_minor, seats.seat_currency,
                selected.payment_id AS fact_payment_id,
                selected.payment_version AS fact_payment_version,
                selected.attempt_number AS fact_attempt_number,
                selected.status AS fact_status,
                selected.amount_minor AS fact_amount_minor,
                selected.currency AS fact_currency,
                selected.hold_expires_at AS fact_hold_expires_at,
                selected.created_at AS fact_created_at,
                selected.captured_at AS fact_captured_at,
                selected.accounted_at AS fact_accounted_at,
                selected.review_status AS fact_review_status,
                selected.signed_success_at AS fact_signed_success_at,
                selected.refunded_amount_minor AS fact_refunded_amount_minor,
                selected.pending_refund_amount_minor AS fact_pending_refund_amount_minor,
                (selected.hold_expires_at > payment_instant.read_at) AS fact_hold_active,
                offered.payment_id AS offered_payment_id,
                offered.status AS offered_status,
                offered.redirect_url AS offered_redirect_url,
                (offered.hold_expires_at > payment_instant.read_at) AS offered_hold_active,
                blocking.blocked_attempts
            FROM grp
            CROSS JOIN payment_instant
            CROSS JOIN money
            CROSS JOIN blocking
            LEFT JOIN seats ON true
            LEFT JOIN selected ON true
            LEFT JOIN offered ON true
            ORDER BY seats.seat_created_at, seats.registration_id
            SQL;
    }
}
