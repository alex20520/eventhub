<?php

declare(strict_types=1);

namespace App\Registration;

use App\Event\Entity\Event;
use App\Identity\EmailAddress;
use App\Notification\EmailQueue;
use App\Registration\Entity\Registration;
use App\Registration\Entity\RegistrationGroup;
use App\Registration\Entity\RegistrationHistory;
use App\Registration\Entity\RegistrationRequestKey;
use App\Registration\Exception\RegistrationRejected;
use App\Registration\Repository\SeatLedger;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;

final class CreateRegistration
{
    public const HOLD_MINUTES = 15;
    private const OPERATION = 'createRegistrationGroup';

    private readonly SeatLedger $ledger;

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly EmailQueue $emails,
        private readonly ManagerRegistry $registry,
    ) {
        $this->ledger = new SeatLedger($entityManager->getConnection(), $entityManager);
    }

    /** @param list<SeatParticipant> $participants */
    public function create(string $authorId, string $authorEmail, string $eventId, array $participants, ?string $idempotencyKey, ?string $registrationMode = null): GroupResult
    {
        if (count($participants) < 1 || count($participants) > RepresentativeLimit::MAX_SEATS) {
            throw RegistrationRejected::malformedBody('A registration must contain one to five participants.');
        }
        $participants = array_map(static fn (SeatParticipant $seat): SeatParticipant => new SeatParticipant(trim($seat->name), $seat->normalizedEmail()), $participants);
        $emails = array_map(static fn (SeatParticipant $seat): string => $seat->email, $participants);
        $duplicates = array_keys(array_filter(array_count_values($emails), static fn (int $count): bool => $count > 1));
        if ([] !== $duplicates) {
            throw RegistrationRejected::duplicateParticipant($duplicates);
        }
        $personal = [EmailAddress::normalize($authorEmail)] === $emails;
        $payload = [$eventId, array_map(static fn (SeatParticipant $seat): array => [$seat->name, $seat->email], $participants)];
        if (null !== $registrationMode) {
            $payload[] = $registrationMode;
        }
        $hash = hash('sha256', json_encode($payload, JSON_THROW_ON_ERROR));
        $connection = $this->entityManager->getConnection();
        $connection->beginTransaction();

        try {
            $event = $this->ledger->lockEvent($eventId);
            if (null !== $idempotencyKey && null !== ($key = $this->ledger->findReplayKey($authorId, self::OPERATION, $idempotencyKey))) {
                $result = $this->replay($key, $hash);
            } else {
                if (null !== $registrationMode && (!in_array($registrationMode, ['self', 'group'], true) || ('self' === $registrationMode && !$personal))) {
                    throw RegistrationRejected::malformedBody('Invalid registration mode for these participants.');
                }
                $result = $this->apply($authorId, $authorEmail, $event ?? throw RegistrationRejected::eventNotFound(), $participants, $idempotencyKey, $hash, $registrationMode ?? ($personal ? 'self' : 'group'));
            }
            $this->entityManager->flush();
            $connection->commit();

            return $result;
        } catch (\Throwable $error) {
            if ($connection->isTransactionActive()) {
                $connection->rollBack();
            }
            // Восстанавливаем тот же ленивый EntityManager, чтобы старые ссылки остались рабочими.
            $this->registry->resetManager();
            if ($error instanceof UniqueConstraintViolationException && null !== $idempotencyKey) {
                $key = $this->ledger->findReplayKey($authorId, self::OPERATION, $idempotencyKey);
                if (null !== $key) {
                    return $this->replay($key, $hash);
                }
            }

            throw $error;
        }
    }

    /** @param list<SeatParticipant> $participants */
    private function apply(string $authorId, string $authorEmail, LockedEvent $event, array $participants, ?string $key, string $hash, string $registrationMode): GroupResult
    {
        $available = Availability::calculate($event, $this->ledger->occupiedAt($event->sourceId, $event->now));
        if (!$available->canRegister) {
            throw match ($available->reason) {
                'registration_closed' => RegistrationRejected::registrationClosed(),
                'registration_not_open' => RegistrationRejected::registrationNotOpen($event->registrationOpensAt),
                'capacity_conflict' => RegistrationRejected::capacityConflict(),
                default => RegistrationRejected::noSeats($available->availableSeats),
            };
        }

        $emails = array_map(static fn (SeatParticipant $seat): string => $seat->email, $participants);
        $taken = $this->ledger->emailsHoldingSeats($event->sourceId, $emails, $event->now);
        if ([] !== $taken) {
            throw RegistrationRejected::alreadyRegistered($taken);
        }
        if (count($participants) > $available->availableSeats) {
            throw RegistrationRejected::noSeats($available->availableSeats);
        }
        (new RepresentativeLimit($this->ledger))->ensureRoom($event->sourceId, $authorId, count($participants), $event->now);

        $known = $this->ledger->participantIdsByEmails($emails);
        $free = $event->isFree();
        $status = $free ? RegistrationStatus::Confirmed : RegistrationStatus::PendingPayment;
        $amount = $free ? 0 : $event->priceAmountMinor;
        if ($amount > intdiv(PHP_INT_MAX, count($participants))) {
            throw RegistrationRejected::malformedBody('Сумма заявки превышает допустимый диапазон.');
        }
        // Освобождаем частичный уникальный индекс перед вставкой новых мест.
        $this->ledger->expireStaleHolds($event->sourceId, $event->now);
        $this->entityManager->flush();

        $currency = $free ? null : $event->priceCurrency;
        $deadline = $free ? null : $event->now->add(new \DateInterval('PT15M'));
        $group = new RegistrationGroup($this->ledger->newId(), $this->entityManager->getReference(Event::class, $event->sourceId), $authorId, $deadline, $event->now, $registrationMode);
        $this->ledger->save($group);
        $seats = [];
        foreach ($participants as $participant) {
            $seat = new Registration(
                $this->ledger->newId(), $group, $authorId, $known[$participant->email] ?? null,
                $participant->email, $participant->email, $participant->name, $status, $amount, $currency,
                $free ? null : $event->now, $deadline, $free ? $event->now : null, $event->now, $event->now,
            );
            $this->ledger->save($seat);
            $this->ledger->save(new RegistrationHistory($this->ledger->newId(), $seat, null, $status, $authorId, $event->now));
            $seats[] = new SeatResult($seat->getId(), $participant->name, $status, $amount, $currency);
        }
        $result = new GroupResult($group->getId(), $event->sourceId, $seats, $amount * count($seats), $currency, $deadline);
        if (null !== $key) {
            $this->ledger->save(new RegistrationRequestKey($this->ledger->newId(), $authorId, self::OPERATION, $key, $hash, $group, $result->snapshot(), $event->now));
        }
        if ($free) {
            $payload = [
                'group_id' => $result->groupId,
                'event_id' => $event->sourceId,
                'event_title' => $event->title,
                'starts_at' => $event->startsAt->format(\DateTimeInterface::ATOM),
                'timezone' => $event->timezone,
            ];
            foreach ($participants as $index => $participant) {
                $id = $seats[$index]->registrationId;
                $this->emails->enqueue('registration:'.$id.':confirmed', $participant->email, 'registration_confirmed', [
                    ...$payload, 'registration_id' => $id, 'participant_name' => $participant->name,
                ]);
            }
            $this->emails->enqueue('registration-group:'.$result->groupId.':summary', $authorEmail, 'registration_group_summary', [
                ...$payload, 'participant_names' => array_column($participants, 'name'),
            ]);
        }

        return $result;
    }

    /** @param array{request_hash: string, response_snapshot: string} $key */
    private function replay(array $key, string $hash): GroupResult
    {
        if (!hash_equals($key['request_hash'], $hash)) {
            throw RegistrationRejected::idempotencyConflict();
        }

        return GroupResult::replay(json_decode($key['response_snapshot'], true, 512, JSON_THROW_ON_ERROR));
    }
}
