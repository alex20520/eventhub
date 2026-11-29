<?php

declare(strict_types=1);

namespace App\Registration\Repository;

use App\Identity\EmailAddress;
use App\Identity\Participant;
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
 */
final readonly class MyRegistrationRepository
{
    public function __construct(private EntityManagerInterface $entityManager)
    {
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
     *
     * Период определяется концом мероприятия, а при его отсутствии — началом:
     * `past` включает точное совпадение с моментом чтения, `current` — строго
     * более позднюю границу, `all` не ограничивает период.
     *
     * @return list<array<string, mixed>>
     */
    public function page(Participant $user, string $period, string $locale, int $limit, int $offset): array
    {
        $title = $this->titleExpression($locale);
        $periodFilter = match ($period) {
            'past' => 'boundary <= read_at',
            'current' => 'boundary > read_at',
            default => 'true',
        };
        $direction = 'past' === $period ? 'DESC' : 'ASC';

        return $this->entityManager->getConnection()->fetchAllAssociative(
            "WITH instant AS MATERIALIZED (SELECT date_trunc('second', clock_timestamp()) AS read_at),
             accessible AS (
                SELECT seat.id AS registration_id, seat.group_id, seat.event_id,
                    seat.participant_email_snapshot, seat.participant_name_snapshot,
                    seat.status, seat.price_amount_minor, seat.price_currency, seat.hold_expires_at, seat.created_at,
                    projection.starts_at, projection.ends_at, projection.timezone, projection.published,
                    $title AS title,
                    COALESCE(projection.ends_at, projection.starts_at) AS boundary,
                    instant.read_at,
                    CASE WHEN seat.status = 'pending_payment' AND seat.hold_expires_at <= instant.read_at
                        THEN 'expired' ELSE seat.status END AS effective_status
                FROM registration seat
                JOIN registration_group seat_group ON seat_group.id = seat.group_id
                JOIN event_content projection ON projection.source_id = seat.event_id
                CROSS JOIN instant
                LEFT JOIN event_translation ru ON ru.event_id = projection.source_id AND ru.locale = 'ru'
                LEFT JOIN event_translation en ON en.event_id = projection.source_id AND en.locale = 'en'
                WHERE seat.normalized_email = ? OR seat_group.created_by = ?
             ),
             matches AS (SELECT * FROM accessible WHERE $periodFilter)
             SELECT items.*, totals.total_items
             FROM (SELECT count(*) AS total_items FROM matches) totals
             LEFT JOIN LATERAL (
                SELECT * FROM matches
                ORDER BY starts_at $direction, created_at $direction, registration_id ASC
                LIMIT ? OFFSET ?
             ) items ON true
             ORDER BY items.starts_at $direction, items.created_at $direction, items.registration_id ASC",
            [EmailAddress::normalize($user->email), $user->id, $limit, $offset],
            [ParameterType::STRING, ParameterType::STRING, ParameterType::INTEGER, ParameterType::INTEGER],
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
     * резерва на фактический момент чтения. Право на место проверяет вызывающая
     * сторона через `RegistrationAccess`.
     *
     * Как и страница списка, проекция использует один момент чтения,
     * материализованный из `clock_timestamp()`, а не время начала транзакции.
     * Чтение не меняет сохранённое состояние места.
     *
     * @return array<string, mixed>|null
     */
    public function details(string $registrationId, string $locale): ?array
    {
        $title = $this->titleExpression($locale);
        $row = $this->entityManager->getConnection()->fetchAssociative(
            "WITH instant AS MATERIALIZED (SELECT date_trunc('second', clock_timestamp()) AS read_at)
             SELECT seat.id AS registration_id, seat.group_id, seat.event_id,
                seat.participant_email_snapshot, seat.participant_name_snapshot,
                seat.status, seat.price_amount_minor, seat.price_currency, seat.hold_expires_at, seat.created_at,
                projection.starts_at, projection.ends_at, projection.timezone, projection.published,
                $title AS title,
                CASE WHEN seat.status = 'pending_payment' AND seat.hold_expires_at <= instant.read_at
                    THEN 'expired' ELSE seat.status END AS effective_status
             FROM registration seat
             JOIN event_content projection ON projection.source_id = seat.event_id
             CROSS JOIN instant
             LEFT JOIN event_translation ru ON ru.event_id = projection.source_id AND ru.locale = 'ru'
             LEFT JOIN event_translation en ON en.event_id = projection.source_id AND en.locale = 'en'
             WHERE seat.id = ?",
            [$registrationId],
            [ParameterType::STRING],
        );

        return false === $row ? null : $row;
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
     *
     * @return list<array<string, mixed>>
     */
    public function groupDetails(string $groupId, string $locale): array
    {
        $title = $this->titleExpression($locale);

        return $this->entityManager->getConnection()->fetchAllAssociative(
            "WITH instant AS MATERIALIZED (SELECT date_trunc('second', clock_timestamp()) AS read_at),
             group_seats AS MATERIALIZED (
                SELECT seat.id AS registration_id, seat.group_id,
                    seat.participant_name_snapshot, seat.participant_email_snapshot,
                    seat.status, seat.price_amount_minor, seat.price_currency, seat.created_at,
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
                seats.status, seats.price_amount_minor, seats.price_currency, seats.created_at,
                seats.effective_status,
                seat_group.hold_expires_at AS group_hold_expires_at,
                remaining.amount_minor AS group_amount_minor, group_currency.currency AS group_currency,
                projection.starts_at, projection.ends_at, projection.timezone, projection.published,
                $title AS title
             FROM group_seats seats
             JOIN registration_group seat_group ON seat_group.id = seats.group_id
             JOIN event_content projection ON projection.source_id = seat_group.event_id
             CROSS JOIN remaining
             CROSS JOIN group_currency
             LEFT JOIN event_translation ru ON ru.event_id = projection.source_id AND ru.locale = 'ru'
             LEFT JOIN event_translation en ON en.event_id = projection.source_id AND en.locale = 'en'
             ORDER BY seats.created_at ASC, seats.registration_id ASC",
            [$groupId],
            [ParameterType::STRING],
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
