<?php

declare(strict_types=1);

namespace App\Tests\Registration;

use App\Event\ImportEvent;
use App\Identity\Participant;
use App\Payment\PlanCancellationPayment;
use App\Payment\Repository\PaymentRepository;
use App\Payment\Repository\RefundRepository;
use App\Payment\ReserveRefundIntent;
use App\Registration\CancelRegistration;
use App\Registration\Exception\CancellationRejected;
use App\Registration\RegistrationAccess;
use App\Registration\Repository\SeatLedger;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Process\InputStream;
use Symfony\Component\Process\Process;

#[TestDox('Точные границы отмены после общей блокировки события')]
final class CancellationBoundaryTest extends KernelTestCase
{
    use RegistrationFixtures;

    private EntityManagerInterface $manager;
    private string $eventId;
    private Participant $actor;
    private string $seatId;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->db = self::getContainer()->get(Connection::class);
        $this->manager = self::getContainer()->get(EntityManagerInterface::class);
        $suffix = bin2hex(random_bytes(6));
        $this->eventId = 'cancellation-boundary-'.$suffix;
        $email = 'cancellation-boundary-'.$suffix.'@example.org';
        $this->actor = new Participant($this->seedUser($email), $email, ['ROLE_PARTICIPANT'], 'boundary', '');
        $this->seedEvent($this->eventId);
        $this->seatId = $this->seedSeat($this->eventId, $email, $this->actor->id);
    }

    protected function tearDown(): void
    {
        try {
            if ($this->db->isTransactionActive()) {
                $this->db->rollBack();
            }
            $this->manager->clear();
            $this->db->executeStatement('DELETE FROM registration_group WHERE event_id = ?', [$this->eventId]);
            $this->db->executeStatement('DELETE FROM event_content WHERE source_id = ?', [$this->eventId]);
            $this->db->executeStatement('DELETE FROM identity_user WHERE id = ?', [$this->actor->id]);
        } finally {
            parent::tearDown();
        }
    }

    /** @return iterable<string, array{string, bool, bool}> */
    public static function cutoffInstants(): iterable
    {
        yield 'секунда до границы' => ['11:44:59.000000', true, true];
        yield 'микросекунда до границы' => ['11:44:59.999999', true, true];
        yield 'ровно за 15 минут' => ['11:45:00.000000', true, true];
        yield 'микросекунда после границы' => ['11:45:00.000001', false, true];
        yield 'секунда после границы' => ['11:45:01.000000', false, true];
        yield 'снятое событие на границе' => ['11:45:00.000000', true, false];
        yield 'снятое событие после границы' => ['11:45:00.000001', false, false];
    }

    #[DataProvider('cutoffInstants')]
    #[TestDox('Cutoff включителен без округления и не зависит от публикации')]
    public function testExactCutoff(string $time, bool $accepted, bool $published): void
    {
        $this->db->executeStatement('UPDATE event_content SET starts_at = ?, published = ? WHERE source_id = ?', [
            '2030-01-15 15:00:00+03:00', $published ? 'true' : 'false', $this->eventId,
        ]);
        $this->cancelAt('2030-01-15 '.$time.'+00:00', $accepted, 'cancellation_closed');
    }

    /** @return iterable<string, array{string, bool}> */
    public static function expiryInstants(): iterable
    {
        yield 'микросекунда до истечения' => ['11:44:59.999999', true];
        yield 'ровно в момент истечения' => ['11:45:00.000000', false];
        yield 'микросекунда после истечения' => ['11:45:00.000001', false];
    }

    #[DataProvider('expiryInstants')]
    #[TestDox('Бронь действительна только строго до holdExpiresAt по точному моменту команды')]
    public function testExactExpiry(string $time, bool $accepted): void
    {
        $this->db->executeStatement('UPDATE event_content SET starts_at = ? WHERE source_id = ?', ['2030-01-16 12:00:00+00', $this->eventId]);
        $this->db->executeStatement("UPDATE registration SET status = 'pending_payment', confirmed_at = NULL, hold_created_at = ?, hold_expires_at = ? WHERE id = ?", [
            '2030-01-15 11:30:00+00', '2030-01-15 11:45:00+00', $this->seatId,
        ]);
        $this->cancelAt('2030-01-15 '.$time.'+00:00', $accepted, 'registration_not_cancellable');
    }

    private function cancelAt(string $now, bool $accepted, string $rejectionReason): void
    {
        // Подменяется только результат часов; команда, ORM, транзакция и все
        // остальные запросы работают с PostgreSQL. Реальное ожидание — ниже.
        $connection = DriverManager::getConnection(array_replace($this->db->getParams(), [
            'wrapperClass' => CancellationBoundaryConnection::class,
        ]), $this->db->getConfiguration());
        self::assertInstanceOf(CancellationBoundaryConnection::class, $connection);
        $connection->platform = $this->db->getDatabasePlatform();
        $connection->now = $now;
        $manager = new EntityManager($connection, $this->manager->getConfiguration());
        $registry = $this->createStub(ManagerRegistry::class);
        $registry->method('getManager')->willReturn($manager);
        $registry->method('resetManager')->willReturn($manager);
        $command = new CancelRegistration(
            $registry,
            self::getContainer()->get(RegistrationAccess::class),
            new \App\Payment\ChangeGroupPaymentComposition($manager),
            new PlanCancellationPayment(
                $registry, new PaymentRepository($connection),
                new ReserveRefundIntent($registry, new PaymentRepository($connection), new RefundRepository($connection)),
            ),
        );
        $before = $this->seat();

        try {
            try {
                $result = $command->cancel($this->actor, $this->seatId);
                self::assertTrue($accepted, 'Ожидался отказ на границе.');
                self::assertSame(new \DateTimeImmutable($now)->format('Y-m-d H:i:s.uP'), $result->cancelledAt->format('Y-m-d H:i:s.uP'));
            } catch (CancellationRejected $rejection) {
                self::assertFalse($accepted, $rejection->getMessage());
                self::assertSame($rejectionReason, $rejection->reason);
                self::assertSame(409, $rejection->statusCode);
                self::assertSame('registration_not_cancellable' === $rejectionReason ? ['reason' => 'expired'] : [], $rejection->details);
            }
            self::assertSame(1, $connection->clockReads, 'Для решения часы читаются один раз.');
            if ($accepted) {
                $this->assertAccepted(new \DateTimeImmutable($now));
            } else {
                $this->assertUnchanged($before);
            }
        } finally {
            $manager->clear();
            $connection->close();
        }
    }

    /** @return iterable<string, array{string}> */
    public static function concurrentChanges(): iterable
    {
        yield 'cutoff пройден при ожидании' => ['cutoff'];
        yield 'бронь истекла при ожидании' => ['expiry'];
        yield 'импорт перенёс начало ближе' => ['earlier'];
        yield 'импорт перенёс начало дальше' => ['later'];
    }

    #[DataProvider('concurrentChanges')]
    #[TestDox('После фактического ожидания общей блокировки проверяются новое время и принятый перенос')]
    public function testChecksAfterWaitingForEventLock(string $change): void
    {
        $boundary = new \DateTimeImmutable((string) $this->db->fetchOne("SELECT date_trunc('second', clock_timestamp()) + interval '4 seconds'"));
        if ('cutoff' === $change) {
            $this->db->executeStatement('UPDATE event_content SET starts_at = ? WHERE source_id = ?', [$boundary->modify('+15 minutes')->format('c'), $this->eventId]);
        } elseif ('expiry' === $change) {
            $this->db->executeStatement("UPDATE registration SET status = 'pending_payment', confirmed_at = NULL, hold_created_at = ?, hold_expires_at = ? WHERE id = ?", [
                $boundary->modify('-15 minutes')->format('c'), $boundary->format('c'), $this->seatId,
            ]);
        } elseif ('later' === $change) {
            $this->db->executeStatement("UPDATE event_content SET starts_at = clock_timestamp() + interval '5 minutes' WHERE source_id = ?", [$this->eventId]);
        }
        $before = $this->seat();
        $this->db->beginTransaction();
        $newStart = null;
        if (in_array($change, ['earlier', 'later'], true)) {
            $newStart = new \DateTimeImmutable((string) $this->db->fetchOne("SELECT date_trunc('second', clock_timestamp()) + interval '".('earlier' === $change ? '5 minutes' : '2 days')."'"));
            $this->importStart($newStart);
        } else {
            (new SeatLedger($this->db, $this->manager))->lockEventRow($this->eventId);
        }
        $holderPid = (int) $this->db->fetchOne('SELECT pg_backend_pid()');
        $input = new InputStream();
        $process = new Process([
            PHP_BINARY, __DIR__.'/../Fixtures/cancellation-boundary.php', $this->seatId, $this->actor->id, $this->actor->email,
        ], dirname(__DIR__, 2), ['APP_ENV' => 'test', 'APP_DEBUG' => '1'], $input, 15);

        try {
            $process->start();
            self::assertTrue($process->waitUntil(static fn (string $type, string $output): bool => str_contains($output, 'READY:')), $process->getErrorOutput());
            self::assertSame(1, preg_match('/READY:(\d+)/', $process->getOutput(), $matches));
            $workerPid = (int) $matches[1];
            $input->write("GO\n");
            $input->close();
            $deadline = microtime(true) + 5;
            do {
                $blocked = (int) $this->db->fetchOne('SELECT count(*) FROM unnest(pg_blocking_pids(CAST(? AS integer))) AS pid WHERE pid = ?', [$workerPid, $holderPid]);
                if (1 === $blocked || !$process->isRunning()) {
                    break;
                }
                usleep(1000);
            } while (microtime(true) < $deadline);
            self::assertSame(1, $blocked, 'Отмена должна реально ждать соединение записи/импорта. '.$process->getOutput().$process->getErrorOutput());
            if (in_array($change, ['cutoff', 'expiry'], true)) {
                self::assertLessThan($boundary, $this->databaseNow(), 'Запрос начал ожидание до временной границы.');
                while ($this->databaseNow() <= $boundary) {
                    usleep(1000);
                }
            }
            $releasedAt = $this->databaseNow();
            $this->db->commit();
            self::assertSame(0, $process->wait(), $process->getErrorOutput());
            self::assertSame(1, preg_match('/RESULT:([^\n]+)/', $process->getOutput(), $matches), $process->getOutput());
            $result = json_decode($matches[1], true, 512, JSON_THROW_ON_ERROR);
            if ('later' === $change) {
                self::assertTrue($result['accepted']);
                $cancelledAt = new \DateTimeImmutable($result['cancelledAt']);
                self::assertGreaterThanOrEqual($releasedAt, $cancelledAt, 'Момент команды получен после ожидания.');
                $this->assertAccepted($cancelledAt);
                $snapshot = $this->db->fetchAssociative('SELECT starts_at_at_cancellation, event_source_version FROM registration_cancellation WHERE registration_id = ?', [$this->seatId]);
                self::assertEquals($newStart, new \DateTimeImmutable($snapshot['starts_at_at_cancellation']));
                self::assertSame(2, (int) $snapshot['event_source_version']);
            } else {
                self::assertFalse($result['accepted']);
                self::assertSame(409, $result['status']);
                self::assertSame('expiry' === $change ? 'registration_not_cancellable' : 'cancellation_closed', $result['reason']);
                self::assertSame('expiry' === $change ? ['reason' => 'expired'] : [], $result['details']);
                $this->assertUnchanged($before);
            }
            if (null !== $newStart) {
                self::assertEquals($newStart, new \DateTimeImmutable((string) $this->db->fetchOne('SELECT starts_at FROM event_content WHERE source_id = ?', [$this->eventId])));
                self::assertSame(1, (int) $this->db->fetchOne('SELECT count(*) FROM event_reschedule WHERE event_id = ? AND source_version = 2', [$this->eventId]));
            }
        } finally {
            if ($this->db->isTransactionActive()) {
                $this->db->rollBack();
            }
            if ($process->isRunning()) {
                $process->stop(0);
            }
        }
    }

    private function importStart(\DateTimeImmutable $startsAt): void
    {
        self::assertSame(ImportEvent::APPLIED, (new ImportEvent($this->manager))->apply([
            'sourceId' => $this->eventId, 'sourceVersion' => 2, 'published' => false,
            'startsAt' => $startsAt->format('c'), 'timezone' => 'Europe/Moscow',
            'capacity' => 10, 'format' => 'online', 'cityCode' => 'msk', 'topicCode' => 'tech',
            'priceAmountMinor' => null, 'priceCurrency' => null, 'registrationOpensAt' => null,
            'organizerId' => null, 'coverImageUrl' => null, 'venue' => null, 'speakers' => [],
            'translations' => ['ru' => ['title' => 'Перенос', 'description' => '', 'programme' => null]],
        ]));
        $this->manager->flush();
    }

    private function databaseNow(): \DateTimeImmutable
    {
        return new \DateTimeImmutable((string) $this->db->fetchOne('SELECT clock_timestamp()'));
    }

    /** @return array<string, mixed> */
    private function seat(): array
    {
        return $this->db->fetchAssociative('SELECT * FROM registration WHERE id = ?', [$this->seatId]);
    }

    /** @param array<string, mixed> $before */
    private function assertUnchanged(array $before): void
    {
        self::assertSame($before, $this->seat(), 'Отказ не меняет место, его сроки и цену.');
        self::assertSame(0, (int) $this->db->fetchOne('SELECT count(*) FROM registration_cancellation WHERE registration_id = ?', [$this->seatId]));
        self::assertSame(0, (int) $this->db->fetchOne('SELECT count(*) FROM registration_history WHERE registration_id = ?', [$this->seatId]));
    }

    private function assertAccepted(\DateTimeImmutable $at): void
    {
        $seat = $this->seat();
        self::assertSame('cancelled', $seat['status']);
        self::assertEquals($at, new \DateTimeImmutable($seat['cancelled_at']));
        $snapshots = $this->db->fetchFirstColumn('SELECT cancelled_at FROM registration_cancellation WHERE registration_id = ?', [$this->seatId]);
        self::assertCount(1, $snapshots);
        self::assertEquals($at, new \DateTimeImmutable($snapshots[0]));
        self::assertSame(1, (int) $this->db->fetchOne("SELECT count(*) FROM registration_history WHERE registration_id = ? AND to_status = 'cancelled'", [$this->seatId]));
    }
}

final class CancellationBoundaryConnection extends Connection
{
    public string $now;
    public int $clockReads = 0;
    public AbstractPlatform $platform;

    public function getDatabasePlatform(): AbstractPlatform
    {
        return $this->platform;
    }

    public function fetchOne(string $query, array $params = [], array $types = []): mixed
    {
        if ('SELECT clock_timestamp()' === $query) {
            ++$this->clockReads;

            return $this->now;
        }

        return parent::fetchOne($query, $params, $types);
    }
}
