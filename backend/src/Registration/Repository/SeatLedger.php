<?php

declare(strict_types=1);

namespace App\Registration\Repository;

use App\Event\Occupancy;
use App\Identity\EmailAddress;
use App\Identity\Participant;
use App\Registration\Entity\Registration;
use App\Registration\Entity\RegistrationCancellation;
use App\Registration\Entity\RegistrationGroup;
use App\Registration\Entity\RegistrationHistory;
use App\Registration\Entity\RegistrationRequestKey;
use App\Registration\LockedEvent;
use App\Registration\RegistrationStatus;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;

final readonly class SeatLedger implements Occupancy
{
    public const OCCUPIED = "(status = 'confirmed' OR (status = 'pending_payment' AND hold_expires_at > ?))";

    public function __construct(
        private Connection $connection,
        private ?EntityManagerInterface $entityManager = null,
    ) {
        if (null !== $entityManager && $entityManager->getConnection() !== $connection) {
            throw new \LogicException('Registration ORM and SQL must share one connection.');
        }
    }

    public function lockEvent(string $eventId): ?LockedEvent
    {
        $row = $this->lockEventRow($eventId);

        return null === $row ? null : LockedEvent::fromRow($row, $this->currentTime());
    }

    /**
     * Общая исключительная блокировка строки мероприятия; отмене нужна ещё
     * `source_version` из этой же строки.
     *
     * @return array<string, mixed>|null
     */
    public function lockEventRow(string $eventId): ?array
    {
        $row = $this->connection->fetchAssociative(
            'SELECT * FROM event_content WHERE source_id = ? FOR UPDATE',
            [$eventId],
        );

        return false === $row ? null : $row;
    }

    public function currentTime(): \DateTimeImmutable
    {
        return new \DateTimeImmutable((string) $this->connection->fetchOne("SELECT date_trunc('second', clock_timestamp())"));
    }

    /** Точный clock_timestamp() без усечения: доли секунды списания и отмены должны оставаться различимыми. */
    public function preciseCurrentTime(): \DateTimeImmutable
    {
        return new \DateTimeImmutable((string) $this->connection->fetchOne('SELECT clock_timestamp()'))
            ->setTimezone(new \DateTimeZone('UTC'));
    }

    public function newId(): string
    {
        return (string) $this->connection->fetchOne('SELECT gen_random_uuid()');
    }

    public function save(Registration|RegistrationCancellation|RegistrationGroup|RegistrationRequestKey|RegistrationHistory $entity): void
    {
        $this->manager()->persist($entity);
    }

    public function expireStaleHolds(string $eventId, \DateTimeImmutable $at): void
    {
        $ids = $this->connection->fetchFirstColumn(
            "SELECT id FROM registration WHERE event_id = ? AND status = 'pending_payment' AND hold_expires_at <= ?",
            [$eventId, self::timestamp($at)],
        );
        foreach ($ids as $id) {
            $seat = $this->manager()->find(Registration::class, $id);
            $this->manager()->refresh($seat);
            $seat->expire($at);
            $this->save(new RegistrationHistory($this->newId(), $seat, RegistrationStatus::PendingPayment, RegistrationStatus::Expired, null, $at));
        }
    }

    public function occupiedSeats(string $eventId): int
    {
        return $this->occupiedAt($eventId, $this->currentTime());
    }

    public function occupiedAt(string $eventId, \DateTimeImmutable $at): int
    {
        return (int) $this->connection->fetchOne(
            'SELECT count(*) FROM registration WHERE event_id = ? AND '.self::OCCUPIED,
            [$eventId, self::timestamp($at)],
        );
    }

    public function hasEligibleOwnSeat(string $eventId, Participant $user, \DateTimeImmutable $at): bool
    {
        return false !== $this->connection->fetchOne(
            'SELECT 1 FROM registration WHERE event_id = ?
             AND (participant_id = ? OR normalized_email = ?) AND '.self::OCCUPIED.' LIMIT 1',
            [$eventId, $user->id, EmailAddress::normalize($user->email), $at->format('Y-m-d H:i:s.uP')],
        );
    }

    /** @param list<string> $emails
     *  @return list<string>
     */
    public function emailsHoldingSeats(string $eventId, array $emails, \DateTimeImmutable $at): array
    {
        return $this->connection->fetchFirstColumn(
            'SELECT normalized_email FROM registration WHERE event_id = ? AND '.self::OCCUPIED.' AND normalized_email IN (?)',
            [$eventId, self::timestamp($at), $emails],
            [\Doctrine\DBAL\ParameterType::STRING, \Doctrine\DBAL\ParameterType::STRING, ArrayParameterType::STRING],
        );
    }

    public function seatsHeldBy(string $eventId, string $authorId, \DateTimeImmutable $at): int
    {
        return (int) $this->connection->fetchOne(
            'SELECT count(*) FROM registration WHERE event_id = ? AND created_by = ? AND '.self::OCCUPIED,
            [$eventId, $authorId, self::timestamp($at)],
        );
    }

    /** @param list<string> $emails
     *  @return array<string, string>
     */
    public function participantIdsByEmails(array $emails): array
    {
        return $this->connection->fetchAllKeyValue(
            'SELECT normalized_email, id::text FROM identity_user WHERE normalized_email IN (?)',
            [$emails],
            [ArrayParameterType::STRING],
        );
    }

    /**
     * Seats of one group that may still be paid at the given moment.
     *
     * The price is the saved per-seat snapshot, never the current event price.
     *
     * @return list<array{id: string, amount_minor: int, currency: ?string}>
     */
    public function payableSeatsForGroup(string $groupId, \DateTimeImmutable $at): array
    {
        $rows = $this->connection->fetchAllAssociative(
            "SELECT id::text AS id, price_amount_minor::text AS amount_minor, price_currency AS currency
             FROM registration
             WHERE group_id = ? AND status = 'pending_payment' AND hold_expires_at > ?
             ORDER BY created_at, id",
            [$groupId, self::timestamp($at)],
        );

        return array_map(static fn (array $row): array => [
            'id' => (string) $row['id'],
            'amount_minor' => (int) $row['amount_minor'],
            'currency' => null === $row['currency'] ? null : (string) $row['currency'],
        ], $rows);
    }

    /** @return array{request_hash: string, response_snapshot: string}|null */
    public function findReplayKey(string $ownerId, string $operation, string $key): ?array
    {
        $row = $this->connection->fetchAssociative(
            'SELECT request_hash, response_snapshot FROM registration_request_key WHERE owner_id = ? AND operation = ? AND idempotency_key = ?',
            [$ownerId, $operation, $key],
        );

        return false === $row ? null : $row;
    }

    /** @return list<array<string, mixed>> */
    public function seatsVisibleTo(string $participantId, string $normalizedEmail): array
    {
        return $this->connection->fetchAllAssociative(
            'SELECT id::text AS registration_id, group_id::text AS group_id, event_id, status, hold_expires_at::text
             FROM registration WHERE (participant_id = ? OR normalized_email = ? OR created_by = ?) AND '.self::OCCUPIED.'
             ORDER BY created_at, id',
            [$participantId, $normalizedEmail, $participantId, self::timestamp($this->currentTime())],
        );
    }

    private function manager(): EntityManagerInterface
    {
        return $this->entityManager ?? throw new \LogicException('Persistence requires the scenario EntityManager.');
    }

    public static function timestamp(\DateTimeImmutable $at): string
    {
        return $at->format('Y-m-d H:i:sP');
    }
}
