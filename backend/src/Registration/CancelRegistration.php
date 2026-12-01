<?php

declare(strict_types=1);

namespace App\Registration;

use App\Identity\Participant;
use App\Payment\ChangeGroupPaymentComposition;
use App\Payment\PlanCancellationPayment;
use App\Registration\Entity\Registration;
use App\Registration\Entity\RegistrationCancellation;
use App\Registration\Entity\RegistrationHistory;
use App\Registration\Entity\RegistrationRequestKey;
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
    private const string OPERATION = 'cancelRegistration';

    private const string UUID = '/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/i';

    public function __construct(
        private readonly ManagerRegistry $registry,
        private readonly RegistrationAccess $access,
        private readonly ChangeGroupPaymentComposition $paymentComposition,
        private readonly PlanCancellationPayment $paymentPlan,
    ) {
    }

    public function cancel(Participant $user, string $registrationId, ?string $idempotencyKey = null): CancellationResult
    {
        if (null !== $idempotencyKey && mb_strlen($idempotencyKey) > 200) {
            throw CancellationRejected::invalidKey();
        }
        $idempotencyKey = null === $idempotencyKey || '' === trim($idempotencyKey) ? null : $idempotencyKey;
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
            $manager->refresh($seat);
            // Место могло измениться между поиском и блокировкой.
            if (!$this->access->canCancelSeat($user, $seat)) {
                throw CancellationRejected::notFound();
            }
            $repository = new CancellationRepository($manager);
            $hash = hash('sha256', $seat->getId());
            $key = null;
            if (null !== $idempotencyKey) {
                $repository->lockRequestKey($user->id, $idempotencyKey);
                $key = $ledger->findReplayKey($user->id, self::OPERATION, $idempotencyKey);
                if (null !== $key && !hash_equals((string) $key['request_hash'], $hash)) {
                    throw CancellationRejected::keyConflict();
                }
            }
            // Единственный точный момент после получения обеих блокировок.
            $now = $ledger->preciseCurrentTime();
            $result = $this->apply($manager, $ledger, $seat, $eventRow, $user, $now);
            if (null !== $idempotencyKey && null === $key) {
                // Ключ связывается с местом, а не с ответом: финансовые факты
                // на повторе читаются заново, снимок отмены остаётся прежним.
                $ledger->save(new RegistrationRequestKey(
                    $ledger->newId(), $user->id, self::OPERATION, $idempotencyKey,
                    $hash, $seat->getGroup(), ['registrationId' => $seat->getId()], $now,
                ));
            }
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
        $snapshot = new RegistrationCancellation(
            $cancellationId,
            $seat,
            $user->id,
            $now,
            $event->startsAt,
            (int) $eventRow['source_version'],
        );
        $ledger->save($snapshot);
        $ledger->save(new RegistrationHistory(
            $ledger->newId(),
            $seat,
            $from,
            RegistrationStatus::Cancelled,
            $user->id,
            $now,
        ));
        $this->paymentComposition->change($seat->getGroup(), $now);
        $this->paymentPlan->plan($snapshot);

        return CancellationResult::fromSnapshot($snapshot);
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
