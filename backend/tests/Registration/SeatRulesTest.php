<?php

declare(strict_types=1);

namespace App\Tests\Registration;

use App\Registration\CreateRegistration;
use App\Registration\Exception\RegistrationRejected;
use App\Registration\RegistrationStatus;
use App\Registration\SeatParticipant;
use Doctrine\DBAL\Connection;
use App\Registration\RepresentativeLimit;
use App\Registration\Repository\SeatLedger;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

#[TestDox('Правила принятия именной заявки')]
final class SeatRulesTest extends KernelTestCase
{
    use RegistrationFixtures;

    private CreateRegistration $createRegistration;
    private string $sourceId;
    private string $author;
    private const AUTHOR_EMAIL = 'author@example.org';

    protected function setUp(): void
    {
        self::bootKernel();
        $this->db = self::getContainer()->get(Connection::class);
        $this->createRegistration = self::getContainer()->get(CreateRegistration::class);
        $this->sourceId = 'rules-'.bin2hex(random_bytes(6));
        $this->author = $this->seedUser(self::AUTHOR_EMAIL);
        // Операция заявки работает в вложенной транзакции (savepoint), поэтому
        // откат наружной не оставляет следов в общей тестовой базе.
        $this->db->beginTransaction();
    }

    protected function tearDown(): void
    {
        if ($this->db->isTransactionActive()) {
            $this->db->rollBack();
        }
        self::ensureKernelShutdown();
    }

    #[TestDox('Бесплатная заявка на несколько участников создаёт подтверждённые места и письма')]
    public function testFreeGroupIsConfirmedAndQueuesLetters(): void
    {
        $this->seedEvent($this->sourceId);

        $result = $this->create([
            new SeatParticipant('Иван', 'ivan@example.org'),
            new SeatParticipant('Мария', 'maria@example.org'),
            new SeatParticipant('Пётр', 'petr@example.org'),
        ]);

        self::assertCount(3, $result->seats);
        self::assertNull($result->holdExpiresAt);
        self::assertSame(0, $result->amountMinor);
        foreach ($result->seats as $seat) {
            self::assertSame(RegistrationStatus::Confirmed, $seat->status);
            self::assertSame(0, $seat->amountMinor);
        }
        self::assertSame(3, $this->countSeats($this->sourceId, 'confirmed'));

        $letters = $this->db->fetchAllAssociative(
            'SELECT template, recipient_email FROM email_delivery WHERE payload::text LIKE ? ORDER BY template, recipient_email',
            ['%'.$this->sourceId.'%'],
        );
        self::assertSame([
            ['template' => 'registration_confirmed', 'recipient_email' => 'ivan@example.org'],
            ['template' => 'registration_confirmed', 'recipient_email' => 'maria@example.org'],
            ['template' => 'registration_confirmed', 'recipient_email' => 'petr@example.org'],
            ['template' => 'registration_group_summary', 'recipient_email' => self::AUTHOR_EMAIL],
        ], $letters);
    }

    #[TestDox('Платная заявка замораживает места на 15 минут с общей датой и снимком цены')]
    public function testPaidGroupSharesHoldAndPriceSnapshot(): void
    {
        $this->seedEvent($this->sourceId, ['priceAmountMinor' => 9900, 'priceCurrency' => 'RUB']);

        $result = $this->create([
            new SeatParticipant('Иван', 'ivan@example.org'),
            new SeatParticipant('Мария', 'maria@example.org'),
        ]);

        self::assertSame(19800, $result->amountMinor);
        self::assertNotNull($result->holdExpiresAt);
        self::assertEqualsWithDelta(
            time() + CreateRegistration::HOLD_MINUTES * 60,
            $result->holdExpiresAt->getTimestamp(),
            2,
        );

        $rows = $this->db->fetchAllAssociative(
            'SELECT status, price_amount_minor, price_currency, hold_expires_at, confirmed_at
               FROM registration WHERE group_id = ? ORDER BY participant_email_snapshot',
            [$result->groupId],
        );
        self::assertCount(2, $rows);
        foreach ($rows as $row) {
            self::assertSame('pending_payment', $row['status']);
            self::assertSame('9900', (string) $row['price_amount_minor']);
            self::assertSame('RUB', $row['price_currency']);
            self::assertNull($row['confirmed_at']);
        }
        // Общий срок резерва: одна дата на все места группы и на саму группу.
        self::assertSame(1, (int) $this->db->fetchOne(
            'SELECT count(DISTINCT hold_expires_at) FROM registration WHERE group_id = ?',
            [$result->groupId],
        ));
        self::assertEqualsWithDelta(
            $result->holdExpiresAt->getTimestamp(),
            strtotime((string) $this->db->fetchOne(
                'SELECT hold_expires_at FROM registration_group WHERE id = ?',
                [$result->groupId],
            )),
            2,
        );
        self::assertSame(0, (int) $this->db->fetchOne(
            'SELECT count(*) FROM email_delivery WHERE payload::text LIKE ?',
            ['%'.$this->sourceId.'%'],
        ), 'Письмо подтверждения шлёт модуль оплаты после списания');
    }

    #[TestDox('Изменение цены не меняет уже созданные места, а новая заявка получает новую цену')]
    public function testPriceChangeKeepsOldSeatsAndAppliesToNewOnes(): void
    {
        $this->seedEvent($this->sourceId, ['priceAmountMinor' => 9900, 'priceCurrency' => 'RUB']);
        $first = $this->create([new SeatParticipant('Иван', 'ivan@example.org')]);

        $this->db->executeStatement(
            'UPDATE event_content SET price_amount_minor = 12000 WHERE source_id = ?',
            [$this->sourceId],
        );
        $second = $this->create([new SeatParticipant('Мария', 'maria@example.org')]);

        self::assertSame(9900, $first->seats[0]->amountMinor);
        self::assertSame(12000, $second->seats[0]->amountMinor);
        self::assertSame(
            ['9900', '12000'],
            $this->db->fetchFirstColumn(
                'SELECT price_amount_minor::text FROM registration
                  WHERE event_id = ? ORDER BY registration.price_amount_minor',
                [$this->sourceId],
            ),
        );
    }

    #[TestDox('Одинаковый адрес в одной заявке отклоняется целиком, места не создаются')]
    public function testDuplicateEmailInsideRequestRejectsWholeGroup(): void
    {
        $this->seedEvent($this->sourceId, ['capacity' => 10]);

        $rejection = $this->reject(fn () => $this->create([
            new SeatParticipant('Иван', 'ivan@example.org'),
            new SeatParticipant('Иван второй', 'IVAN@example.org '),
        ]));

        self::assertSame('duplicate_participant', $rejection->reason);
        self::assertSame(['ivan@example.org'], $rejection->details['emails']);
        self::assertSame(0, $this->countSeats($this->sourceId));
    }

    #[TestDox('Адрес с активным местом отклоняется, после отзыва места принимается снова')]
    public function testEmailWithActiveSeatIsRejectedUntilSeatIsReleased(): void
    {
        $this->seedEvent($this->sourceId);
        $this->seedSeat($this->sourceId, 'guest@example.org', $this->author);

        $rejection = $this->reject(fn () => $this->create([new SeatParticipant('Гость', 'guest@example.org')]));
        self::assertSame('already_registered', $rejection->reason);
        self::assertSame(['guest@example.org'], $rejection->details['emails']);

        $this->db->executeStatement(
            "UPDATE registration SET status = 'cancelled', cancelled_at = now() WHERE event_id = ?",
            [$this->sourceId],
        );
        $result = $this->create([new SeatParticipant('Гость', 'guest@example.org')]);

        self::assertSame(RegistrationStatus::Confirmed, $result->seats[0]->status);
    }

    #[TestDox('Заявка, которая не помещается, отклоняется целиком с остатком мест')]
    public function testGroupThatDoesNotFitIsRejectedAtomically(): void
    {
        $this->seedEvent($this->sourceId, ['capacity' => 2]);
        $this->seedSeat($this->sourceId, 'occupied@example.org', $this->author);

        $rejection = $this->reject(fn () => $this->create([
            new SeatParticipant('Иван', 'ivan@example.org'),
            new SeatParticipant('Мария', 'maria@example.org'),
        ]));

        self::assertSame('no_seats', $rejection->reason);
        self::assertSame(1, $rejection->details['available']);
        self::assertSame(1, $this->countSeats($this->sourceId), 'Ни одного места сверх уже занятого');
    }

    #[TestDox('Заявка до объявления открытия и после закрытия события отклоняется')]
    public function testRegistrationWindows(): void
    {
        $this->seedEvent($this->sourceId, ['opensAt' => (new \DateTimeImmutable('+2 days'))->format('Y-m-d H:i:sP')]);
        $rejection = $this->reject(fn () => $this->create([new SeatParticipant('Иван', 'ivan@example.org')]));
        self::assertSame('registration_not_open', $rejection->reason);
        self::assertArrayHasKey('registration_opens_at', $rejection->details);

        $this->seedEvent($later = $this->sourceId.'-unpublished', ['published' => false]);
        self::assertSame('registration_closed', $this->reject(fn () => $this->create(
            [new SeatParticipant('Иван', 'ivan@example.org')],
            $later,
        ))->reason);

        $this->seedEvent($started = $this->sourceId.'-started', ['startsAt' => (new \DateTimeImmutable('-1 hour'))->format('Y-m-d H:i:sP')]);
        self::assertSame('registration_closed', $this->reject(fn () => $this->create(
            [new SeatParticipant('Иван', 'ivan@example.org')],
            $started,
        ))->reason);
    }

    #[TestDox('Просроченный резерв освобождает места до расчёта остатка без отдельного процесса')]
    public function testExpiredHoldFreesSeatWithoutWorker(): void
    {
        $this->seedEvent($this->sourceId, ['capacity' => 1, 'priceAmountMinor' => 5000, 'priceCurrency' => 'RUB']);
        $held = $this->create([new SeatParticipant('Иван', 'ivan@example.org')]);
        self::assertSame('pending_payment', $held->seats[0]->status->value);

        // Воркер не запускался: срок просрочен, а состояние ещё не обновлено.
        $this->db->executeStatement(
            'UPDATE registration
                SET hold_created_at = now() - interval \'20 minutes\',
                    hold_expires_at = now() - interval \'1 minute\'
              WHERE event_id = ?',
            [$this->sourceId],
        );

        // Остаток считается с учётом истечения: новое место свободно для другого адреса.
        $released = $this->create([new SeatParticipant('Мария', 'maria@example.org')]);
        self::assertSame('pending_payment', $released->seats[0]->status->value);
        self::assertSame(1, $this->countSeats($this->sourceId, 'expired'));
        self::assertSame(1, $this->countSeats($this->sourceId, 'pending_payment'));

        // Освободившееся место можно занять снова тем же адресом.
        $this->db->executeStatement(
            'UPDATE registration
                SET hold_created_at = now() - interval \'20 minutes\',
                    hold_expires_at = now() - interval \'1 minute\'
              WHERE event_id = ? AND status = ?',
            [$this->sourceId, 'pending_payment'],
        );
        $again = $this->create([new SeatParticipant('Иван', 'ivan@example.org')]);

        self::assertSame('pending_payment', $again->seats[0]->status->value);
        self::assertSame(2, $this->countSeats($this->sourceId, 'expired'));
    }

    #[TestDox('Закрытое событие отклоняет заявку, не пытаясь обновить просроченный резерв')]
    public function testClosedEventDoesNotWriteExpiredHolds(): void
    {
        $this->seedEvent($this->sourceId, ['published' => false]);
        $old = $this->seedSeat($this->sourceId, 'stale@example.org', $this->author, [
            'status' => 'pending_payment', 'holdExpiresAt' => (new \DateTimeImmutable('+1 minute'))->format('c'),
        ]);
        $this->db->executeStatement("UPDATE registration SET hold_created_at = now() - interval '20 minutes', hold_expires_at = now() - interval '1 minute' WHERE id = ?", [$old]);
        $this->db->executeStatement("ALTER TABLE registration ADD CONSTRAINT test_no_expiration_on_rejection CHECK (status <> 'expired') NOT VALID");

        self::assertSame('registration_closed', $this->reject(fn () => $this->create([new SeatParticipant('Иван', 'ivan@example.org')]))->reason);
        self::assertSame('pending_payment', $this->db->fetchOne('SELECT status FROM registration WHERE id = ?', [$old]));
    }

    #[TestDox('Лимит представителя считает только учитываемые места')]
    public function testRepresentativeLimitCountsOnlyActiveSeats(): void
    {
        $this->seedEvent($this->sourceId, ['capacity' => 50]);
        foreach (['a@example.org', 'b@example.org', 'c@example.org', 'd@example.org'] as $index => $email) {
            $this->seedSeat($this->sourceId, $email, $this->author);
        }
        $this->seedSeat($this->sourceId, 'old@example.org', $this->author, ['status' => 'expired']);
        $this->seedSeat($this->sourceId, 'gone@example.org', $this->author, ['status' => 'cancelled']);

        $rejection = $this->reject(fn () => $this->create([
            new SeatParticipant('Пятый', 'e@example.org'),
            new SeatParticipant('Шестой', 'f@example.org'),
        ]));

        self::assertSame('representative_limit_exceeded', $rejection->reason);
        self::assertSame(['limit' => 5, 'remaining' => 1], $rejection->details);

        $fifth = $this->create([new SeatParticipant('Пятый', 'e@example.org')]);
        self::assertCount(1, $fifth->seats);
    }

    #[TestDox('Меньшая вместимость помечает событие конфликтом и блокирует заявки до исправления')]
    public function testCapacityConflictBlocksRegistrationsUntilSourceIsFixed(): void
    {
        $this->seedEvent($this->sourceId, ['capacity' => 1]);
        $this->create([new SeatParticipant('Иван', 'ivan@example.org')]);

        // Так поступает импорт, когда источник объявил вместимость ниже занятой.
        $this->db->executeStatement(
            "UPDATE event_content SET capacity = 0, sync_status = 'sync_conflict', sync_conflict_detected_at = now()
             WHERE source_id = ?",
            [$this->sourceId],
        );

        self::assertSame('capacity_conflict', $this->reject(fn () => $this->create(
            [new SeatParticipant('Мария', 'maria@example.org')],
        ))->reason);

        $this->db->executeStatement(
            "UPDATE event_content SET capacity = 5, sync_status = 'synced', sync_conflict_detected_at = NULL, sync_conflict_details = NULL
             WHERE source_id = ?",
            [$this->sourceId],
        );
        self::assertCount(1, $this->create([new SeatParticipant('Мария', 'maria@example.org')])->seats);
    }

    #[TestDox('Повтор запроса возвращает ту же заявку, другое тело под тем же ключом — конфликт')]
    public function testIdempotencyKeyReplaysGroupAndRejectsDifferentBody(): void
    {
        $this->seedEvent($this->sourceId, ['capacity' => 10]);
        $participants = [new SeatParticipant('Иван', 'ivan@example.org')];

        $first = $this->create($participants, idempotencyKey: 'key-1');
        $replay = $this->create($participants, idempotencyKey: 'key-1');
        self::assertSame($first->groupId, $replay->groupId);
        self::assertTrue($replay->replayed);
        self::assertSame(1, $this->countSeats($this->sourceId));

        $otherAuthor = $this->seedUser('other-author@example.org');
        $otherAuthorGroup = $this->create(
            [new SeatParticipant('Другой представитель', 'other-author@example.org')],
            idempotencyKey: 'key-1',
            authorId: $otherAuthor,
        );
        self::assertNotSame($first->groupId, $otherAuthorGroup->groupId, 'Ключ действует в области автора');

        $rejection = $this->reject(fn () => $this->create(
            [new SeatParticipant('Другой', 'other@example.org')],
            idempotencyKey: 'key-1',
        ));
        self::assertSame('idempotency_key_conflict', $rejection->reason);
    }

    #[TestDox('Откат заявки не оставляет ни мест, ни писем')]
    public function testRollbackLeavesNoSeatsAndNoLetters(): void
    {
        $this->seedEvent($this->sourceId, ['capacity' => 1]);
        $this->create([new SeatParticipant('Иван', 'ivan@example.org')]);

        try {
            $this->create([
                new SeatParticipant('Мария', 'maria@example.org'),
                new SeatParticipant('Пётр', 'petr@example.org'),
            ]);
            self::fail('Заявка на одно место должна была отклониться');
        } catch (RegistrationRejected) {
            // Транзакция откатана внутри CreateRegistration.
        }

        self::assertSame(1, $this->countSeats($this->sourceId));
        self::assertSame(0, (int) $this->db->fetchOne(
            'SELECT count(*) FROM email_delivery WHERE payload::text LIKE ? AND recipient_email = ?',
            ['%petr@example.org%', 'petr@example.org'],
        ));
    }

    #[TestDox('Отсутствующее событие отклоняется без создания мест')]
    public function testUnknownEvent(): void
    {
        $rejection = $this->reject(fn () => $this->create(
            [new SeatParticipant('Иван', 'ivan@example.org')],
            'missing-event',
        ));

        self::assertSame('event_not_found', $rejection->reason);
        self::assertSame(404, $rejection->statusCode);
    }

    #[TestDox('Сбой финального flush откатывает истечение, группу, места, ключ, историю и письма')]
    public function testFinalFlushFailureRollsBackEveryEffectAndManagerRecovers(): void
    {
        $this->seedEvent($this->sourceId, ['capacity' => 10]);
        $old = $this->seedSeat($this->sourceId, 'stale@example.org', $this->author, [
            'status' => 'pending_payment', 'holdExpiresAt' => (new \DateTimeImmutable('+1 minute'))->format('c'),
        ]);
        $this->db->executeStatement("UPDATE registration SET hold_created_at = now() - interval '20 minutes', hold_expires_at = now() - interval '1 second' WHERE id = ?", [$old]);
        // The final ORM INSERT fails only after the preliminary expiration flush
        // and email INSERTs have succeeded.
        $this->db->executeStatement("ALTER TABLE registration ADD CONSTRAINT test_reject_name CHECK (participant_name_snapshot <> 'FAIL')");
        try {
            $this->create([new SeatParticipant('FAIL', 'new@example.org')], idempotencyKey: 'failed-key');
            self::fail('Expected a final database constraint failure.');
        } catch (\Doctrine\DBAL\Exception\DriverException) {
            self::assertSame('pending_payment', $this->db->fetchOne('SELECT status FROM registration WHERE id = ?', [$old]));
            self::assertSame(1, $this->countSeats($this->sourceId));
            self::assertSame(1, (int) $this->db->fetchOne('SELECT count(*) FROM registration_group WHERE event_id = ?', [$this->sourceId]));
            self::assertSame(0, (int) $this->db->fetchOne('SELECT count(*) FROM registration_request_key WHERE idempotency_key = ?', ['failed-key']));
            self::assertSame(0, (int) $this->db->fetchOne('SELECT count(*) FROM registration_history WHERE registration_id = ?', [$old]));
            self::assertSame(0, (int) $this->db->fetchOne('SELECT count(*) FROM email_delivery WHERE payload::text LIKE ?', ['%'.$this->sourceId.'%']));
        } finally {
            $this->db->executeStatement('ALTER TABLE registration DROP CONSTRAINT test_reject_name');
        }
        $result = $this->create([new SeatParticipant('Recovered', 'new@example.org')], idempotencyKey: 'failed-key');
        self::assertCount(1, $result->seats);
        self::assertSame('expired', $this->db->fetchOne('SELECT status FROM registration WHERE id = ?', [$old]));
    }

    #[TestDox('Повтор хранит исходный порядок, цену, статусы и срок после любых изменений мест')]
    public function testReplayIsImmutableAfterStateChanges(): void
    {
        $this->seedEvent($this->sourceId, ['priceAmountMinor' => 9900, 'priceCurrency' => 'RUB']);
        $participants = [new SeatParticipant('Second', 'second@example.org'), new SeatParticipant('First', 'first@example.org')];
        $first = $this->create($participants, idempotencyKey: 'stable-key');
        foreach (['confirmed', 'expired', 'cancelled'] as $status) {
            $this->db->executeStatement('UPDATE registration SET status = ?, price_amount_minor = 1 WHERE group_id = ?', [$status, $first->groupId]);
            $replay = $this->create($participants, idempotencyKey: 'stable-key');
            self::assertTrue($replay->replayed);
            self::assertSame($first->snapshot(), $replay->snapshot());
        }
        self::assertSame(2, $this->countSeats($this->sourceId));
        self::assertSame(0, (int) $this->db->fetchOne('SELECT count(*) FROM email_delivery WHERE payload::text LIKE ?', ['%'.$this->sourceId.'%']));
    }

    #[TestDox('Все платные сроки в ORM, БД и ответе равны принятому моменту плюс 900 секунд')]
    public function testDeadlinePrecisionAndOccupancyBoundary(): void
    {
        $this->seedEvent($this->sourceId, ['priceAmountMinor' => 100, 'priceCurrency' => 'RUB']);
        $first = $this->create([new SeatParticipant('Paid', 'paid@example.org')]);
        $row = $this->db->fetchAssociative('SELECT hold_created_at, hold_expires_at FROM registration WHERE group_id = ?', [$first->groupId]);
        $accepted = new \DateTimeImmutable($row['hold_created_at']);
        $deadline = new \DateTimeImmutable($row['hold_expires_at']);
        self::assertSame('000000', $accepted->format('u'));
        self::assertSame(900, $deadline->getTimestamp() - $accepted->getTimestamp());
        self::assertEquals($deadline, $first->holdExpiresAt);
        $ledger = self::getContainer()->get(SeatLedger::class);
        self::assertSame(1, $ledger->occupiedAt($this->sourceId, $deadline->modify('-1 second')));
        self::assertSame(0, $ledger->occupiedAt($this->sourceId, $deadline));
        self::assertSame(0, $ledger->occupiedAt($this->sourceId, $deadline->modify('+1 second')));
    }

    #[TestDox('Проверку лимита можно повторно использовать для позднего восстановления старой группы')]
    public function testRestorationLimitUsesNewActiveSeatsAndIgnoresExpired(): void
    {
        $this->seedEvent($this->sourceId, ['capacity' => 50]);
        $this->seedSeat($this->sourceId, 'old@example.org', $this->author, ['status' => 'expired']);
        foreach (range(1, 5) as $index) {
            $this->seedSeat($this->sourceId, 'new'.$index.'@example.org', $this->author);
        }
        $ledger = self::getContainer()->get(SeatLedger::class);
        $event = $ledger->lockEvent($this->sourceId);
        $limit = new RepresentativeLimit($ledger);
        self::assertSame('representative_limit_exceeded', $this->reject(
            fn () => $limit->ensureRoom($this->sourceId, $this->author, 1, $event->now),
        )->reason);
    }

    /** @param list<SeatParticipant> $participants */
    private function create(
        array $participants,
        ?string $eventId = null,
        ?string $idempotencyKey = null,
        ?string $authorId = null,
    ) {
        return $this->createRegistration->create(
            $authorId ?? $this->author,
            self::AUTHOR_EMAIL,
            $eventId ?? $this->sourceId,
            $participants,
            $idempotencyKey,
        );
    }

    private function reject(callable $action): RegistrationRejected
    {
        try {
            $action();
        } catch (RegistrationRejected $rejection) {
            return $rejection;
        }

        self::fail('Ожидался отказ заявки');
    }
}
