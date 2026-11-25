<?php

declare(strict_types=1);

namespace App\Tests\Registration;

use App\Registration\CreateRegistration;
use App\Registration\DTO\Output\RegistrationOutputDTO;
use App\Registration\Repository\SeatLedger;
use App\Registration\SeatParticipant;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

#[TestDox('Секундная точность момента принятия платной заявки')]
final class FractionalAcceptanceTimeTest extends KernelTestCase
{
    use RegistrationFixtures;

    private CreateRegistration $createRegistration;
    private string $sourceId;
    private string $authorId;
    private string $authorEmail;
    private string $participantSuffix;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->db = self::getContainer()->get(Connection::class);
        $this->createRegistration = self::getContainer()->get(CreateRegistration::class);
        $this->participantSuffix = bin2hex(random_bytes(8));
        $this->sourceId = 'fractional-'.$this->participantSuffix;
        $this->authorEmail = 'fractional-author-'.$this->participantSuffix.'@example.org';
        $this->authorId = $this->seedUser($this->authorEmail);
        $this->db->beginTransaction();
    }

    protected function tearDown(): void
    {
        if ($this->db->isTransactionActive()) {
            $this->db->rollBack();
        }
        self::ensureKernelShutdown();
    }

    #[TestDox('Один момент принятия из БД задаёт все сроки, снимок, ответ и границу занятости')]
    public function testPaidRegistrationUsesOneSecondPrecisionAcceptedDatabaseInstant(): void
    {
        $this->seedEvent($this->sourceId, ['priceAmountMinor' => 9900, 'priceCurrency' => 'RUB']);
        $participants = [
            new SeatParticipant('Иван', 'ivan-'.$this->participantSuffix.'@example.org'),
            new SeatParticipant('Мария', 'maria-'.$this->participantSuffix.'@example.org'),
        ];
        $key = 'fractional-key-'.$this->participantSuffix;

        $before = $this->fractionalDatabaseNow();
        $result = $this->createRegistration->create(
            $this->authorId,
            $this->authorEmail,
            $this->sourceId,
            $participants,
            $key,
        );
        $after = new \DateTimeImmutable((string) $this->db->fetchOne('SELECT clock_timestamp()'));

        $groupRow = $this->db->fetchAssociative(
            'SELECT created_at, hold_expires_at FROM registration_group WHERE id = ?',
            [$result->groupId],
        );
        $seatRows = $this->db->fetchAllAssociative(
            'SELECT created_at, hold_created_at, hold_expires_at FROM registration
              WHERE group_id = ? ORDER BY participant_email_snapshot',
            [$result->groupId],
        );
        self::assertIsArray($groupRow);
        self::assertCount(2, $seatRows);

        $accepted = new \DateTimeImmutable((string) $seatRows[0]['hold_created_at']);
        $deadline = new \DateTimeImmutable((string) $groupRow['hold_expires_at']);
        $canonical = static fn (\DateTimeImmutable $instant): string => $instant->format('Y-m-d H:i:s.uP');
        $floorToSecond = static fn (\DateTimeImmutable $instant): \DateTimeImmutable => new \DateTimeImmutable(
            $instant->format('Y-m-d H:i:sP'),
        );

        self::assertSame('000000', $accepted->format('u'));
        self::assertSame('000000', $deadline->format('u'));
        self::assertGreaterThanOrEqual($floorToSecond($before)->getTimestamp(), $accepted->getTimestamp());
        self::assertLessThanOrEqual($floorToSecond($after)->getTimestamp(), $accepted->getTimestamp());
        self::assertSame(900, $deadline->getTimestamp() - $accepted->getTimestamp());

        $groupCreatedAt = new \DateTimeImmutable((string) $groupRow['created_at']);
        self::assertSame('000000', $groupCreatedAt->format('u'));
        self::assertSame($canonical($accepted), $canonical($groupCreatedAt));

        foreach ($seatRows as $seatRow) {
            $seatCreatedAt = new \DateTimeImmutable((string) $seatRow['created_at']);
            $holdCreatedAt = new \DateTimeImmutable((string) $seatRow['hold_created_at']);
            $holdExpiresAt = new \DateTimeImmutable((string) $seatRow['hold_expires_at']);

            self::assertSame('000000', $seatCreatedAt->format('u'));
            self::assertSame('000000', $holdCreatedAt->format('u'));
            self::assertSame('000000', $holdExpiresAt->format('u'));
            self::assertSame($canonical($accepted), $canonical($seatCreatedAt));
            self::assertSame($canonical($accepted), $canonical($holdCreatedAt));
            self::assertSame($canonical($deadline), $canonical($holdExpiresAt));
        }

        self::assertNotNull($result->holdExpiresAt);
        self::assertSame($canonical($deadline), $canonical($result->holdExpiresAt));
        $expectedOutputDeadline = $deadline->format(\DateTimeInterface::RFC3339);
        $snapshot = $result->snapshot();
        self::assertSame($expectedOutputDeadline, $snapshot['holdExpiresAt']);
        self::assertSame($expectedOutputDeadline, RegistrationOutputDTO::fromResult($result)->holdExpiresAt);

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
        self::assertSame($expectedOutputDeadline, $storedSnapshot['holdExpiresAt']);

        $replay = $this->createRegistration->create(
            $this->authorId,
            $this->authorEmail,
            $this->sourceId,
            $participants,
            $key,
        );
        self::assertTrue($replay->replayed);
        self::assertNotNull($replay->holdExpiresAt);
        self::assertSame($canonical($deadline), $canonical($replay->holdExpiresAt));
        self::assertSame($snapshot, $replay->snapshot());
        self::assertSame($expectedOutputDeadline, RegistrationOutputDTO::fromResult($replay)->holdExpiresAt);

        $ledger = self::getContainer()->get(SeatLedger::class);
        self::assertSame(2, $ledger->occupiedAt($this->sourceId, $deadline->modify('-1 second')));
        self::assertSame(0, $ledger->occupiedAt($this->sourceId, $deadline));
        self::assertSame(0, $ledger->occupiedAt($this->sourceId, $deadline->modify('+1 second')));
    }

    private function fractionalDatabaseNow(): \DateTimeImmutable
    {
        for ($attempt = 0; $attempt < 5; ++$attempt) {
            $now = new \DateTimeImmutable((string) $this->db->fetchOne('SELECT clock_timestamp()'));
            if ('000000' !== $now->format('u')) {
                return $now;
            }
        }

        self::fail('БД не вернула дробную часть секунды за пять попыток');
    }
}
