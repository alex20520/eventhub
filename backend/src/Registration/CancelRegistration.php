<?php

declare(strict_types=1);

namespace App\Registration;

use App\Identity\Participant;
use App\Registration\Entity\Registration;
use App\Registration\Entity\RegistrationCancellation;
use App\Registration\Entity\RegistrationHistory;
use App\Registration\Exception\CancellationRejected;
use App\Registration\Repository\CancellationRepository;
use App\Registration\Repository\SeatLedger;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;

/**
 * Отмена одного места участником, автором группы или администратором.
 *
 * Место, снимок отмены и одна запись истории фиксируются в короткой транзакции
 * под общей блокировкой строки мероприятия; шлюз и почта здесь не вызываются.
 * Разрешённые роли дают только доступ к месту: сроки, истечение и снимок у всех
 * вызывающих одни и те же.
 */
final class CancelRegistration
{
    public const int CUTOFF_MINUTES = 15;

    private const string UUID = '/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/i';

    public function __construct(
        private readonly ManagerRegistry $registry,
        private readonly RegistrationAccess $access,
    ) {
    }

    public function cancel(Participant $user, string $registrationId): CancellationResult
    {
        // PostgreSQL ожидает uuid: иначе текстовый идентификатор другого вида дал
        // бы ошибку приведения вместо одинакового для чужих и неизвестных 404.
        if (1 !== preg_match(self::UUID, $registrationId)) {
            throw CancellationRejected::notFound();
        }
        $manager = $this->manager();
        $connection = $manager->getConnection();
        $ledger = new SeatLedger($connection, $manager);
        $connection->beginTransaction();

        try {
            $seat = $manager->find(Registration::class, $registrationId);
            if (null === $seat || !$this->access->canCancelSeat($user, $seat)) {
                throw CancellationRejected::notFound();
            }
            $eventRow = $ledger->lockEventRow($seat->getGroup()->getEvent()->getSourceId());
            if (null === $eventRow) {
                throw CancellationRejected::notFound();
            }
            // Единственный точный момент после получения блокировки: он же
            // граница истечения брони, cutoff и сохраняемый cancelled_at.
            $now = $ledger->preciseCurrentTime();
            $manager->refresh($seat);
            // Место могло измениться между поиском и блокировкой.
            if (!$this->access->canCancelSeat($user, $seat)) {
                throw CancellationRejected::notFound();
            }
            $result = $this->apply($manager, $ledger, $seat, $eventRow, $user, $now);
            $manager->flush();
            $connection->commit();

            return $result;
        } catch (\Throwable $error) {
            if ($connection->isTransactionActive()) {
                $connection->rollBack();
            }
            // Сбой flush закрывает общий EntityManager, а откат оставляет в нём
            // неприменённые изменения места; без сброса последующие запросы в том
            // же процессе получили бы закрытый менеджер с устаревшими данными.
            $this->registry->resetManager();

            throw $error;
        }
    }

    /** @param array<string, mixed> $eventRow */
    private function apply(
        EntityManagerInterface $manager,
        SeatLedger $ledger,
        Registration $seat,
        array $eventRow,
        Participant $user,
        \DateTimeImmutable $now,
    ): CancellationResult {
        if (RegistrationStatus::Cancelled === $seat->getStatus()) {
            $stored = (new CancellationRepository($manager))->findForSeat($seat->getId());
            if (null === $stored) {
                throw CancellationRejected::notCancellable('cancelled');
            }

            return CancellationResult::fromSnapshot($stored);
        }
        if (!$this->holdsSeat($seat, $now)) {
            throw CancellationRejected::notCancellable('expired');
        }
        $event = LockedEvent::fromRow($eventRow, $now);
        // Граница включительно: отмена ровно за 15 минут до начала принимается.
        if ($now > $event->startsAt->modify('-'.self::CUTOFF_MINUTES.' minutes')) {
            throw CancellationRejected::closed();
        }

        $from = $seat->getStatus();
        $cancellationId = $ledger->newId();
        $seat->cancel($now);
        $ledger->save(new RegistrationCancellation(
            $cancellationId,
            $seat,
            $user->id,
            $now,
            $event->startsAt,
            (int) $eventRow['source_version'],
        ));
        $ledger->save(new RegistrationHistory(
            $ledger->newId(),
            $seat,
            $from,
            RegistrationStatus::Cancelled,
            $user->id,
            $now,
        ));

        return new CancellationResult($cancellationId, $seat->getId(), $seat->getGroup()->getId(), $now);
    }

    /** Действующее место — подтверждённое либо неоплаченная бронь с неистёкшим сроком. */
    private function holdsSeat(Registration $seat, \DateTimeImmutable $now): bool
    {
        return match ($seat->getStatus()) {
            RegistrationStatus::Confirmed => true,
            RegistrationStatus::PendingPayment => null !== $seat->getHoldExpiresAt() && $seat->getHoldExpiresAt() > $now,
            default => false,
        };
    }

    private function manager(): EntityManagerInterface
    {
        $manager = $this->registry->getManager();
        if (!$manager instanceof EntityManagerInterface) {
            throw new \LogicException('Cancellation requires the ORM entity manager.');
        }

        return $manager;
    }
}
