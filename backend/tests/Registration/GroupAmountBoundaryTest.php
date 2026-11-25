<?php

declare(strict_types=1);

namespace App\Tests\Registration;

use App\Registration\CreateRegistration;
use App\Registration\Exception\RegistrationRejected;
use App\Registration\GroupResult;
use App\Registration\RegistrationStatus;
use App\Registration\SeatParticipant;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

#[TestDox('Граница денежной суммы групповой заявки')]
final class GroupAmountBoundaryTest extends KernelTestCase
{
    use RegistrationFixtures;

    private CreateRegistration $createRegistration;
    private string $sourceId;
    private string $authorId;
    private string $authorEmail;
    private string $suffix;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->db = self::getContainer()->get(Connection::class);
        $this->db->beginTransaction();
        $this->createRegistration = self::getContainer()->get(CreateRegistration::class);
        $this->suffix = bin2hex(random_bytes(8));
        $this->sourceId = 'group-amount-'.$this->suffix;
        $this->authorEmail = 'amount-author-'.$this->suffix.'@example.org';
        $this->authorId = $this->seedUser($this->authorEmail);
    }

    protected function tearDown(): void
    {
        if ($this->db->isTransactionActive()) {
            $this->db->rollBack();
        }
        self::ensureKernelShutdown();
    }

    public static function groupAmountBoundaries(): iterable
    {
        yield 'one participant at PHP_INT_MAX accepted' => [1, PHP_INT_MAX, true];
        yield 'group of 2 at representable maximum accepted' => [2, intdiv(PHP_INT_MAX, 2), true];
        yield 'group of 2 above PHP_INT_MAX rejected' => [2, intdiv(PHP_INT_MAX, 2) + 1, false];
        yield 'group of 5 at representable maximum accepted' => [5, intdiv(PHP_INT_MAX, 5), true];
        yield 'group of 5 above PHP_INT_MAX rejected' => [5, intdiv(PHP_INT_MAX, 5) + 1, false];
    }

    #[DataProvider('groupAmountBoundaries')]
    #[TestDox('Представимая сумма сохраняется точно, а переполнение отклоняется без записей')]
    public function testGroupAmountAtIntegerBoundary(int $groupSize, int $unitPrice, bool $accepted): void
    {
        $this->seedEvent($this->sourceId, [
            'capacity' => $groupSize + 1,
            'priceAmountMinor' => $unitPrice,
            'priceCurrency' => 'RUB',
        ]);
        $participants = $this->participants($groupSize);
        $key = 'amount-key-'.$this->suffix;
        $staleId = null;

        if (!$accepted) {
            $staleId = $this->seedSeat($this->sourceId, 'stale-'.$this->suffix.'@example.org', $this->authorId, [
                'status' => 'pending_payment',
                'holdExpiresAt' => (new \DateTimeImmutable('+15 minutes'))->format('c'),
            ]);
            $this->db->executeStatement(
                "UPDATE registration SET hold_created_at = now() - interval '20 minutes', hold_expires_at = now() - interval '5 minutes' WHERE id = ?",
                [$staleId],
            );
        }

        if ($accepted) {
            $result = $this->create($participants, $key);
            $this->assertAccepted($result, $participants, $unitPrice, $key);

            return;
        }

        $before = $this->registrationWrites($key);
        $rejection = $this->reject(fn () => $this->create($participants, $key));

        self::assertSame('invalid_registration_request', $rejection->reason);
        self::assertSame(422, $rejection->statusCode);
        $after = $this->registrationWrites($key);
        self::assertSame($before, $after, 'Отказ не должен оставлять группу, места, ключ, историю или письма');
        self::assertSame(0, $after['key']);
        self::assertSame('pending_payment', $this->db->fetchOne(
            'SELECT status FROM registration WHERE id = ?',
            [$staleId],
        ), 'Предварительное истечение резерва тоже должно откатиться');

        $representablePrice = intdiv(PHP_INT_MAX, $groupSize);
        $this->db->executeStatement(
            'UPDATE event_content SET price_amount_minor = ? WHERE source_id = ?',
            [$representablePrice, $this->sourceId],
        );
        $recovered = $this->create($participants, $key);

        self::assertFalse($recovered->replayed);
        $this->assertAccepted($recovered, $participants, $representablePrice, $key);
        self::assertSame('expired', $this->db->fetchOne(
            'SELECT status FROM registration WHERE id = ?',
            [$staleId],
        ));
    }

    /** @param list<SeatParticipant> $participants */
    private function assertAccepted(
        GroupResult $result,
        array $participants,
        int $unitPrice,
        string $key,
    ): void {
        $expectedTotal = $unitPrice * count($participants);
        self::assertSame($expectedTotal, $result->amountMinor);
        self::assertSame('RUB', $result->currency);
        self::assertCount(count($participants), $result->seats);

        $snapshot = $result->snapshot();
        self::assertSame($expectedTotal, $snapshot['amountMinor']);
        foreach ($result->seats as $index => $seat) {
            self::assertSame($participants[$index]->name, $seat->participantName);
            self::assertSame(RegistrationStatus::PendingPayment, $seat->status);
            self::assertSame($unitPrice, $seat->amountMinor);
            self::assertSame('RUB', $seat->currency);
            self::assertSame($unitPrice, $snapshot['seats'][$index]['amountMinor']);
        }

        $rows = $this->db->fetchAllAssociative(
            'SELECT participant_name_snapshot, participant_email_snapshot,
                    price_amount_minor::text AS price_amount_minor, price_currency
               FROM registration WHERE group_id = ? ORDER BY participant_email_snapshot',
            [$result->groupId],
        );
        self::assertCount(count($participants), $rows);
        foreach ($rows as $index => $row) {
            self::assertSame($participants[$index]->name, $row['participant_name_snapshot']);
            self::assertSame($participants[$index]->email, $row['participant_email_snapshot']);
            self::assertSame((string) $unitPrice, $row['price_amount_minor']);
            self::assertSame('RUB', $row['price_currency']);
        }

        $storedSnapshot = json_decode(
            (string) $this->db->fetchOne(
                'SELECT response_snapshot FROM registration_request_key
                  WHERE owner_id = ? AND idempotency_key = ?',
                [$this->authorId, $key],
            ),
            true,
            512,
            JSON_THROW_ON_ERROR,
        );
        self::assertSame($snapshot, $storedSnapshot);
    }

    /** @return array{groups: int, seats: int, key: int, history: int, emails: int} */
    private function registrationWrites(string $key): array
    {
        return [
            'groups' => (int) $this->db->fetchOne(
                'SELECT count(*) FROM registration_group WHERE event_id = ?',
                [$this->sourceId],
            ),
            'seats' => $this->countSeats($this->sourceId),
            'key' => (int) $this->db->fetchOne(
                'SELECT count(*) FROM registration_request_key WHERE owner_id = ? AND idempotency_key = ?',
                [$this->authorId, $key],
            ),
            'history' => (int) $this->db->fetchOne(
                'SELECT count(*) FROM registration_history h
                   JOIN registration r ON r.id = h.registration_id WHERE r.event_id = ?',
                [$this->sourceId],
            ),
            'emails' => (int) $this->db->fetchOne(
                'SELECT count(*) FROM email_delivery WHERE payload::text LIKE ?',
                ['%'.$this->sourceId.'%'],
            ),
        ];
    }

    /** @return list<SeatParticipant> */
    private function participants(int $groupSize): array
    {
        $participants = [];
        for ($index = 0; $index < $groupSize; ++$index) {
            $participants[] = new SeatParticipant(
                'Участник '.($index + 1),
                'participant-'.$index.'-'.$this->suffix.'@example.org',
            );
        }

        return $participants;
    }

    /** @param list<SeatParticipant> $participants */
    private function create(array $participants, string $key): GroupResult
    {
        return $this->createRegistration->create(
            $this->authorId,
            $this->authorEmail,
            $this->sourceId,
            $participants,
            $key,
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
