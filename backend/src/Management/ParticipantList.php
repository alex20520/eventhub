<?php

declare(strict_types=1);

namespace App\Management;

use App\Identity\EmployeeFeatureAccess;
use App\Identity\Participant;
use App\Payment\Money;
use App\Payment\Repository\CancellationFinancialRepository;
use App\Registration\ReadRegistrationActions;
use App\Registration\Repository\SeatLedger;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;

final readonly class ParticipantList
{
    public function __construct(private Connection $db, private ReadRegistrationActions $actions, private EmployeeFeatureAccess $features) {}

    /** @param list<string> $statuses */
    public function read(string $id, ?string $organizer, string $locale, array $statuses, int $page, int $size, Participant $user): ManagementParticipants|int
    {
        $occupied = str_replace('?', 'statement_timestamp()', SeatLedger::OCCUPIED);
        $effective = ParticipantStatusFilter::effectiveSql('e.at');
        $financial = CancellationFinancialRepository::projectionSql();
        $rows = $this->db->fetchAllAssociative(
            "WITH event AS (
                SELECT e.*, coalesce(t.title, e.title) AS localized_title, statement_timestamp() AS at,
                    (CAST(:organizer AS uuid) IS NULL OR EXISTS (
                        SELECT 1 FROM organizer_assignment a JOIN identity_user u USING (organizer_source_id)
                        WHERE a.event_id = e.source_id AND u.id = :organizer
                    )) AS permitted
                FROM event_content e LEFT JOIN event_translation t ON t.event_id = e.source_id AND t.locale = :locale
                WHERE e.source_id = :id
            ), seats AS (
                SELECT r.*, $effective AS effective_status
                FROM registration r JOIN event e ON e.permitted AND r.event_id = e.source_id
            ), filtered AS (SELECT * FROM seats WHERE effective_status IN (:statuses)),
            selected AS (SELECT * FROM filtered ORDER BY created_at, id LIMIT :size OFFSET :offset)
            SELECT e.*, (SELECT count(*) FROM seats WHERE $occupied) AS occupied,
                (SELECT count(*) FROM filtered) AS total, s.id AS registration_id, s.group_id,
                s.participant_name_snapshot, s.participant_email_snapshot, s.status, s.effective_status,
                s.created_at AS registered_at, s.hold_expires_at, s.price_amount_minor AS seat_price,
                s.price_currency AS seat_currency, e.at AS preview_at,
                (SELECT row_to_json(f)::text FROM ($financial WHERE r.id = s.id) f) AS financial_snapshot
            FROM event e LEFT JOIN selected s ON true ORDER BY s.created_at, s.id",
            ['id' => $id, 'organizer' => $organizer, 'locale' => $locale, 'statuses' => $statuses,
                'size' => $size, 'offset' => ($page - 1) * $size],
            ['statuses' => ArrayParameterType::STRING, 'size' => ParameterType::INTEGER, 'offset' => ParameterType::INTEGER],
        );
        if ([] === $rows) {
            return 404;
        }
        $first = $rows[0];
        if (!in_array($first['permitted'], [true, 1, '1', 't'], true)) {
            return 403;
        }
        $items = [];
        foreach ($rows as &$row) {
            $row['price_amount_minor'] = $row['seat_price'];
            $row['price_currency'] = $row['seat_currency'];
        }
        unset($row);
        foreach ($this->actions->enrich($rows) as $row) {
            if (null === $row['registration_id']) {
                continue;
            }
            $items[] = [
                'registrationId' => $row['registration_id'], 'groupId' => $row['group_id'], 'eventId' => $id,
                'participantName' => $row['participant_name_snapshot'], 'participantEmail' => $row['participant_email_snapshot'],
                'status' => $row['effective_status'], 'createdAt' => (new \DateTimeImmutable($row['registered_at']))->format(DATE_ATOM),
                'holdExpiresAt' => null === $row['hold_expires_at'] ? null : (new \DateTimeImmutable($row['hold_expires_at']))->format(DATE_ATOM),
                'amountMinor' => Money::wire((int) $row['seat_price']), 'currency' => $row['seat_currency'],
                'financial' => $row['financial'], 'payment' => $row['payment'] ?? [], 'refund' => $row['refund'] ?? [],
                'actions' => ['cancel' => null === $organizer ? $row['actions']->cancel : null],
            ];
        }
        $event = EventList::event($first, $this->features->isAvailable($user, $id));
        return new ManagementParticipants($event, $items, $event['availability']['calculatedAt'], [
            'page' => $page, 'pageSize' => $size, 'totalItems' => (int) $first['total'],
        ]);
    }
}
