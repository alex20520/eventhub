<?php

declare(strict_types=1);

namespace App\Registration\Repository;

use App\Identity\EmailAddress;
use App\Identity\Participant;
use App\Payment\Repository\CancellationFinancialRepository;
use App\Payment\Repository\PaymentStatusRepository;
use App\Registration\Entity\Registration;
use App\Registration\Entity\RegistrationGroup;
use Doctrine\DBAL\ParameterType;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Чтение мест личного кабинета: объединение собственных мест по подтверждённому
 * нормализованному email и мест групп, созданных пользователем.
 *
 * В отличие от журнала занятости SeatLedger выборка не зависит от статуса места:
 * отменённые и истёкшие места, а также места прошедших мероприятий остаются
 * доступны для чтения. Одиночное условие OR не дублирует место, где пользователь
 * одновременно участник и автор.
 * Место, событие, снимок отмены и Payment читаются одним SQL, поэтому имеют
 * общий MVCC-снимок даже в существующей транзакции READ COMMITTED. Финансовая
 * проекция списка присоединяется после пагинации и не размножает места.
 */
final readonly class MyRegistrationRepository
{
    private const REGISTRATION_MODE = "COALESCE(seat_group.registration_mode, (
            SELECT CASE WHEN count(*) = 1 AND bool_and(original.normalized_email = author.normalized_email) THEN 'self' ELSE 'group' END
            FROM registration original JOIN identity_user author ON author.id = seat_group.created_by
            WHERE original.group_id = seat_group.id
        ))";

    public function __construct(private EntityManagerInterface $entityManager)
    {
    }

    /** @return array{registration_id: string, group_id: string, status: string, hold_expires_at: ?string}|null */
    public function ownActiveForEvent(Participant $user, string $eventId): ?array
    {
        // Авторство группы не означает участие. Истёкшую бронь исключаем без ожидания фонового обработчика.
        $row = $this->entityManager->getConnection()->fetchAssociative(
            "SELECT id AS registration_id, group_id, status, hold_expires_at
             FROM registration
             WHERE event_id = ? AND normalized_email = ?
               AND (status = 'confirmed' OR (status = 'pending_payment' AND hold_expires_at > clock_timestamp()))
             ORDER BY created_at DESC, id DESC
             LIMIT 1",
            [$eventId, EmailAddress::normalize($user->email)],
        );

        return false === $row ? null : $row;
    }

    public function ownSeatInGroup(Participant $user, string $groupId): ?string
    {
        $id = $this->entityManager->getConnection()->fetchOne(
            "SELECT id FROM registration
             WHERE group_id = ? AND normalized_email = ?
             ORDER BY (status = 'confirmed' OR (status = 'pending_payment' AND hold_expires_at > clock_timestamp())) DESC,
                 created_at DESC, id DESC
             LIMIT 1",
            [$groupId, EmailAddress::normalize($user->email)],
        );

        return false === $id ? null : (string) $id;
    }

    /** @return list<Registration> */
    public function findVisibleTo(Participant $user): array
    {
        /** @var list<Registration> $seats */
        $seats = $this->entityManager->createQuery(
            'SELECT seat, registrationGroup
             FROM '.Registration::class.' seat
             JOIN seat.group registrationGroup
             WHERE seat.normalizedEmail = :email OR registrationGroup.createdBy = :authorId
             ORDER BY seat.createdAt ASC, seat.id ASC',
        )
            ->setParameter('email', EmailAddress::normalize($user->email))
            ->setParameter('authorId', $user->id)
            ->getResult();

        return $seats;
    }

    /**
     * Страница доступных мест вместе с общим числом мест после проверки прав и
     * фильтра периода. Одна проекция использует один момент чтения для `items` и
     * `totalItems`: граница периода у них совпадает, а выдача за пределами списка
     * сохраняет корректное `totalItems`.
     *
     * Момент чтения — текущее время БД с точностью до секунды, как в каталоге
     * событий. Материализованный CTE даёт один момент на всю проекцию; время
     * начала уже открытой транзакции моментом чтения не является.
     * Отдельный preview_at сохраняет микросекунды для действий и прогноза
     * отмены, не меняя секундных границ периода и эффективного статуса.
     *
     * Период определяется концом мероприятия, а при его отсутствии — началом:
     * `past` включает точное совпадение с моментом чтения, `current` — строго
     * более позднюю границу, `all` не ограничивает период.
     *
     * Последний принятый перенос присоединяется к событию одним LATERAL с
     * `ORDER BY source_version DESC LIMIT 1`: одна строка на событие не
     * размножает места, а `totalItems` считается по местам до пагинации.
     *
     * @return list<array<string, mixed>>
     */
    public function page(Participant $user, string $period, string $locale, int $limit, int $offset): array
    {
        $title = $this->titleExpression($locale);
        $language = 'en' === $locale ? 'en' : 'ru';
        $periodFilter = match ($period) {
            'past' => 'boundary <= read_at',
            'current' => 'boundary > read_at',
            default => 'true',
        };
        $direction = 'past' === $period ? 'DESC' : 'ASC';
        $financial = CancellationFinancialRepository::projectionSql();
        $payment = PaymentStatusRepository::projectionSql('items.group_id', 'items.read_at');

        return $this->entityManager->getConnection()->fetchAllAssociative(
            "WITH instant AS MATERIALIZED (SELECT date_trunc('second', clock_timestamp()) AS read_at, clock_timestamp() AS preview_at),
             accessible AS (
                SELECT seat.id AS registration_id, seat.group_id, seat.event_id,
                    seat.participant_email_snapshot, seat.participant_name_snapshot,
                    seat.status, seat.price_amount_minor, seat.price_currency, seat.hold_expires_at, seat.created_at,
                    projection.starts_at, projection.ends_at, projection.timezone, projection.published,
                    last_reschedule.old_starts_at AS reschedule_old_starts_at,
                    last_reschedule.new_starts_at AS reschedule_new_starts_at,
                    last_reschedule.old_timezone AS reschedule_old_timezone,
                    last_reschedule.new_timezone AS reschedule_new_timezone,
                    '$language' AS locale, $title AS title,
                    ".self::REGISTRATION_MODE." AS registration_mode,
                    (seat_group.created_by = ?) AS is_group_author,
                    COALESCE(projection.ends_at, projection.starts_at) AS boundary,
                    instant.read_at, instant.preview_at,
                    CASE WHEN seat.status = 'pending_payment' AND seat.hold_expires_at <= instant.read_at
                        THEN 'expired' ELSE seat.status END AS effective_status
                FROM registration seat
                JOIN registration_group seat_group ON seat_group.id = seat.group_id
                JOIN event_content projection ON projection.source_id = seat.event_id
                CROSS JOIN instant
                LEFT JOIN event_translation ru ON ru.event_id = projection.source_id AND ru.locale = 'ru'
                LEFT JOIN event_translation en ON en.event_id = projection.source_id AND en.locale = 'en'
                LEFT JOIN LATERAL (
                    SELECT fact.old_starts_at, fact.new_starts_at, fact.old_timezone, fact.new_timezone
                    FROM event_reschedule fact
                    WHERE fact.event_id = seat.event_id
                    ORDER BY fact.source_version DESC
                    LIMIT 1
                ) last_reschedule ON true
                WHERE seat.normalized_email = ? OR seat_group.created_by = ?
             ),
             matches AS (SELECT * FROM accessible WHERE $periodFilter)
             SELECT items.*, totals.total_items, finances.financial_snapshot, continuation.payment_continuation
             FROM (SELECT count(*) AS total_items FROM matches) totals
             LEFT JOIN LATERAL (
                SELECT * FROM matches
                ORDER BY starts_at $direction, created_at $direction, registration_id ASC
                LIMIT ? OFFSET ?
             ) items ON true
             LEFT JOIN LATERAL (
                SELECT to_jsonb(fact) AS financial_snapshot
                FROM ($financial WHERE r.id = items.registration_id) fact
             ) finances ON true
             LEFT JOIN LATERAL (
                SELECT to_jsonb(state) AS payment_continuation
                FROM ($payment LIMIT 1) state
                WHERE items.is_group_author
             ) continuation ON true
             ORDER BY items.starts_at $direction, items.created_at $direction, items.registration_id ASC",
            [$user->id, EmailAddress::normalize($user->email), $user->id, $limit, $offset],
            [ParameterType::STRING, ParameterType::STRING, ParameterType::STRING, ParameterType::INTEGER, ParameterType::INTEGER],
        );
    }

    /**
     * Пагинация по карточкам: для автора одна группа в каждом периоде, для
     * участника отдельное место. Состав групп присоединяется после LIMIT,
     * поэтому не дробится между страницами; счётчики используют те же карточки.
     * Все периоды, профиль и места читаются из одного снимка и момента БД.
     *
     * @return list<array<string, mixed>>
     */
    public function cabinetPage(Participant $user, string $period, string $locale, int $limit, int $offset): array
    {
        $title = $this->titleExpression($locale);
        $language = 'en' === $locale ? 'en' : 'ru';
        $financial = CancellationFinancialRepository::projectionSql();
        $payment = PaymentStatusRepository::projectionSql('items.group_id', 'items.read_at');

        return $this->entityManager->getConnection()->fetchAllAssociative(
            "WITH instant AS MATERIALIZED (SELECT date_trunc('second', clock_timestamp()) AS read_at, clock_timestamp() AS preview_at),
             accessible AS MATERIALIZED (
                SELECT seat.id AS registration_id, seat.group_id, seat.event_id, seat.normalized_email,
                    seat.participant_email_snapshot, seat.participant_name_snapshot,
                    seat.status, seat.price_amount_minor, seat.price_currency, seat.hold_expires_at, seat.created_at,
                    projection.starts_at, projection.ends_at, projection.timezone, projection.published,
                    last_reschedule.old_starts_at AS reschedule_old_starts_at,
                    last_reschedule.new_starts_at AS reschedule_new_starts_at,
                    last_reschedule.old_timezone AS reschedule_old_timezone,
                    last_reschedule.new_timezone AS reschedule_new_timezone,
                    '$language' AS locale, $title AS title,
                    ".self::REGISTRATION_MODE." AS registration_mode,
                    (seat_group.created_by = ?) AS is_group_author,
                    CASE WHEN seat.status = 'cancelled' THEN 'cancelled'
                        WHEN COALESCE(projection.ends_at, projection.starts_at) <= instant.read_at THEN 'past'
                        ELSE 'current' END AS period,
                    instant.read_at, instant.preview_at,
                    CASE WHEN seat.status = 'pending_payment' AND seat.hold_expires_at <= instant.read_at
                        THEN 'expired' ELSE seat.status END AS effective_status
                FROM registration seat
                JOIN registration_group seat_group ON seat_group.id = seat.group_id
                JOIN event_content projection ON projection.source_id = seat.event_id
                CROSS JOIN instant
                LEFT JOIN event_translation ru ON ru.event_id = projection.source_id AND ru.locale = 'ru'
                LEFT JOIN event_translation en ON en.event_id = projection.source_id AND en.locale = 'en'
                LEFT JOIN LATERAL (
                    SELECT fact.old_starts_at, fact.new_starts_at, fact.old_timezone, fact.new_timezone
                    FROM event_reschedule fact
                    WHERE fact.event_id = seat.event_id
                    ORDER BY fact.source_version DESC
                    LIMIT 1
                ) last_reschedule ON true
                WHERE seat.normalized_email = ? OR seat_group.created_by = ?
             ),
             ranked AS (
                SELECT accessible.*, row_number() OVER (
                    PARTITION BY period, is_group_author, CASE WHEN is_group_author THEN group_id ELSE registration_id END
                    ORDER BY created_at DESC, registration_id ASC
                ) AS position
                FROM accessible
             ),
             cards AS MATERIALIZED (SELECT * FROM ranked WHERE position = 1),
             counts AS (
                SELECT count(*) FILTER (WHERE period = 'current') AS current_count,
                    count(*) FILTER (WHERE period = 'past') AS past_count,
                    count(*) FILTER (WHERE period = 'cancelled') AS cancelled_count,
                    count(*) FILTER (WHERE period = ?) AS total_items
                FROM cards
             ),
             page_cards AS MATERIALIZED (
                SELECT * FROM cards WHERE period = ?
                ORDER BY created_at DESC, registration_id ASC
                LIMIT ? OFFSET ?
             ),
             profile AS (
                SELECT participant_name_snapshot AS profile_name FROM accessible
                WHERE normalized_email = ?
                ORDER BY created_at DESC, registration_id ASC LIMIT 1
             )
             SELECT items.*, cards.registration_id AS card_registration_id, counts.*, profile.profile_name,
                 finances.financial_snapshot, continuation.payment_continuation
             FROM counts
             LEFT JOIN page_cards cards ON true
             LEFT JOIN accessible items ON (cards.is_group_author AND items.group_id = cards.group_id)
                 OR (NOT cards.is_group_author AND items.registration_id = cards.registration_id)
             LEFT JOIN profile ON true
             LEFT JOIN LATERAL (
                SELECT to_jsonb(fact) AS financial_snapshot
                FROM ($financial WHERE r.id = items.registration_id) fact
             ) finances ON true
             LEFT JOIN LATERAL (
                SELECT to_jsonb(state) AS payment_continuation
                FROM ($payment LIMIT 1) state
                WHERE items.is_group_author
             ) continuation ON true
             ORDER BY cards.created_at DESC, cards.registration_id ASC, items.created_at DESC, items.registration_id ASC",
            [$user->id, EmailAddress::normalize($user->email), $user->id, $period, $period, $limit, $offset, EmailAddress::normalize($user->email)],
            [ParameterType::STRING, ParameterType::STRING, ParameterType::STRING, ParameterType::STRING, ParameterType::STRING, ParameterType::INTEGER, ParameterType::INTEGER, ParameterType::STRING],
        );
    }

    /**
     * Место вместе с группой для проверки политики доступа. Загружается один
     * раз одним запросом: `RegistrationAccess` работает с сущностями, а для
     * деталей нужно именно общее правило, которое позже применят и команды отмены.
     */
    public function findSeat(string $registrationId): ?Registration
    {
        /** @var Registration|null $seat */
        $seat = $this->entityManager->createQuery(
            'SELECT seat, seat_group
             FROM '.Registration::class.' seat
             JOIN seat.group seat_group
             WHERE seat.id = :registrationId',
        )
            ->setParameter('registrationId', $registrationId)
            ->getOneOrNullResult();

        return $seat;
    }

    /**
     * Группа для проверки политики доступа. В отличие от мест группы выборка
     * состава здесь не нужна: право определяет только сохранённое авторство.
     */
    public function findGroup(string $groupId): ?RegistrationGroup
    {
        /** @var RegistrationGroup|null $group */
        $group = $this->entityManager->createQuery(
            'SELECT registrationGroup
             FROM '.RegistrationGroup::class.' registrationGroup
             WHERE registrationGroup.id = :groupId',
        )
            ->setParameter('groupId', $groupId)
            ->getOneOrNullResult();

        return $group;
    }

    /**
     * Детали одного места по той же проекции, что и список: актуальное событие
     * (включая снятое с публикации), сохранённые цена и срок брони, действенность
     * резерва на фактический момент чтения и авторство группы для текущего
     * пользователя. Право на место проверяет вызывающая сторона через
     * `RegistrationAccess`; SQL повторяет ограничение внутри снимка выдачи.
     *
     * Как и страница списка, проекция использует один момент чтения,
     * материализованный из `clock_timestamp()`, а не время начала транзакции.
     * Чтение не меняет сохранённое состояние места. Последний принятый перенос
     * начала присоединяется одной строкой по максимальной `source_version`
     * события, поэтому детали и список показывают один и тот же факт.
     *
     * @return array<string, mixed>|null
     */
    public function details(Participant $user, string $registrationId, string $locale): ?array
    {
        $row = $this->entityManager->getConnection()->fetchAssociative(
            $this->detailsProjectionSql($locale).' AND (seat.normalized_email = :email OR seat_group.created_by = :owner)',
            ['owner' => $user->id, 'registrationId' => $registrationId, 'email' => EmailAddress::normalize($user->email)],
        );

        return false === $row ? null : $row;
    }

    /** Проекция места для личного и административного чтения. Допуск проверяет вызывающий. */
    public function detailsProjectionSql(string $locale): string
    {
        $title = $this->titleExpression($locale);
        $language = 'en' === $locale ? 'en' : 'ru';
        $financial = CancellationFinancialRepository::projectionSql();
        $payment = PaymentStatusRepository::projectionSql('seat_group.id', 'instant.read_at');
        return "WITH instant AS MATERIALIZED (SELECT date_trunc('second', clock_timestamp()) AS read_at, clock_timestamp() AS preview_at)
             SELECT seat.id AS registration_id, seat.group_id, seat.event_id,
                seat.participant_email_snapshot, seat.participant_name_snapshot,
                seat.status, seat.price_amount_minor, seat.price_currency, seat.hold_expires_at, seat.created_at,
                projection.starts_at, projection.ends_at, projection.timezone, projection.published,
                last_reschedule.old_starts_at AS reschedule_old_starts_at,
                last_reschedule.new_starts_at AS reschedule_new_starts_at,
                last_reschedule.old_timezone AS reschedule_old_timezone,
                last_reschedule.new_timezone AS reschedule_new_timezone,
                '$language' AS locale, $title AS title, instant.preview_at, finances.financial_snapshot, continuation.payment_continuation,
                ".self::REGISTRATION_MODE." AS registration_mode,
                (seat_group.created_by = :owner) AS is_group_author,
                CASE WHEN seat.status = 'pending_payment' AND seat.hold_expires_at <= instant.read_at
                    THEN 'expired' ELSE seat.status END AS effective_status
             FROM registration seat
             JOIN registration_group seat_group ON seat_group.id = seat.group_id
             JOIN event_content projection ON projection.source_id = seat.event_id
             CROSS JOIN instant
             LEFT JOIN event_translation ru ON ru.event_id = projection.source_id AND ru.locale = 'ru'
             LEFT JOIN event_translation en ON en.event_id = projection.source_id AND en.locale = 'en'
             LEFT JOIN LATERAL (
                SELECT fact.old_starts_at, fact.new_starts_at, fact.old_timezone, fact.new_timezone
                FROM event_reschedule fact
                WHERE fact.event_id = seat.event_id
                ORDER BY fact.source_version DESC
                LIMIT 1
             ) last_reschedule ON true
             LEFT JOIN LATERAL (
                SELECT to_jsonb(fact) AS financial_snapshot
                FROM ($financial WHERE r.id = seat.id) fact
             ) finances ON true
             LEFT JOIN LATERAL (
                SELECT to_jsonb(state) AS payment_continuation
                FROM ($payment LIMIT 1) state
                WHERE seat_group.created_by = :owner
             ) continuation ON true
             WHERE seat.id = :registrationId";
    }

    /**
     * Полный состав группы для её автора. Один снимок даёт действующие состояния
     * мест, сумму оставшихся мест и валюту группы: материализованные CTE считают
     * их по одному моменту чтения, а не по времени начала транзакции.
     *
     * Сумма берётся по сохранённым ценам мест, а не по текущей цене события.
     * Отменённые и истёкшие места остаются в составе, но в сумму не входят;
     * просроченная на момент чтения бронь не считается оставшимся местом.
     * `min(price_currency)` — валюта сохранённых мест группы (NULL у бесплатной).
     * Признак авторства сравнивает `created_by` группы с текущим пользователем
     * в той же проекции, без отдельного запроса на каждое место. Последний
     * принятый перенос присоединяется один раз на событие группы, поэтому
     * состав не размножается.
     *
     * @return list<array<string, mixed>>
     */
    public function groupDetails(Participant $user, string $groupId, string $locale): array
    {
        $title = $this->titleExpression($locale);
        $language = 'en' === $locale ? 'en' : 'ru';
        $financial = CancellationFinancialRepository::projectionSql();
        $payment = PaymentStatusRepository::projectionSql('seat_group.id', 'instant.read_at');

        return $this->entityManager->getConnection()->fetchAllAssociative(
            "WITH instant AS MATERIALIZED (SELECT date_trunc('second', clock_timestamp()) AS read_at, clock_timestamp() AS preview_at),
             group_seats AS MATERIALIZED (
                SELECT seat.id AS registration_id, seat.group_id,
                    seat.participant_name_snapshot, seat.participant_email_snapshot,
                    seat.status, seat.price_amount_minor, seat.price_currency, seat.created_at, seat.hold_expires_at, instant.preview_at,
                    CASE WHEN seat.status = 'pending_payment' AND seat.hold_expires_at <= instant.read_at
                        THEN 'expired' ELSE seat.status END AS effective_status
                FROM registration seat
                CROSS JOIN instant
                WHERE seat.group_id = ?
             ),
             remaining AS MATERIALIZED (
                SELECT COALESCE(sum(price_amount_minor), 0) AS amount_minor
                FROM group_seats
                WHERE effective_status IN ('pending_payment', 'confirmed')
             ),
             group_currency AS MATERIALIZED (SELECT min(price_currency) AS currency FROM group_seats)
             SELECT seats.registration_id, seats.group_id, seat_group.event_id,
                seats.participant_name_snapshot, seats.participant_email_snapshot,
                seats.status, seats.price_amount_minor, seats.price_currency, seats.created_at, seats.hold_expires_at,
                seats.effective_status, seats.preview_at,
                seat_group.hold_expires_at AS group_hold_expires_at,
                remaining.amount_minor AS group_amount_minor, group_currency.currency AS group_currency,
                ".self::REGISTRATION_MODE." AS registration_mode,
                (seat_group.created_by = ?) AS is_group_author,
                projection.starts_at, projection.ends_at, projection.timezone, projection.published,
                last_reschedule.old_starts_at AS reschedule_old_starts_at,
                last_reschedule.new_starts_at AS reschedule_new_starts_at,
                last_reschedule.old_timezone AS reschedule_old_timezone,
                last_reschedule.new_timezone AS reschedule_new_timezone,
                '$language' AS locale, $title AS title, finances.financial_snapshot, continuation.payment_continuation
             FROM group_seats seats
             JOIN registration_group seat_group ON seat_group.id = seats.group_id
             JOIN event_content projection ON projection.source_id = seat_group.event_id
             CROSS JOIN remaining
             CROSS JOIN group_currency
             CROSS JOIN instant
             LEFT JOIN event_translation ru ON ru.event_id = projection.source_id AND ru.locale = 'ru'
             LEFT JOIN event_translation en ON en.event_id = projection.source_id AND en.locale = 'en'
             LEFT JOIN LATERAL (
                SELECT fact.old_starts_at, fact.new_starts_at, fact.old_timezone, fact.new_timezone
                FROM event_reschedule fact
                WHERE fact.event_id = seat_group.event_id
                ORDER BY fact.source_version DESC
                LIMIT 1
             ) last_reschedule ON true
             LEFT JOIN LATERAL (
                SELECT to_jsonb(fact) AS financial_snapshot
                FROM ($financial WHERE r.id = seats.registration_id) fact
             ) finances ON true
             LEFT JOIN LATERAL (
                SELECT to_jsonb(state) AS payment_continuation
                FROM ($payment LIMIT 1) state
             ) continuation ON true
             WHERE seat_group.created_by = ?
             ORDER BY seats.created_at ASC, seats.registration_id ASC",
            [$groupId, $user->id, $user->id],
            [ParameterType::STRING, ParameterType::STRING, ParameterType::STRING],
        );
    }

    /** Название с русским fallback по правилам контента каталога. */
    private function titleExpression(string $locale): string
    {
        $title = "CASE WHEN ru.event_id IS NULL THEN projection.title ELSE COALESCE(ru.title, '') END";
        if ('en' === $locale) {
            $title = "COALESCE(en.title, $title)";
        }

        return $title;
    }
}
