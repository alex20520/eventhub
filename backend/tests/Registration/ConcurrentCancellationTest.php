<?php

declare(strict_types=1);

namespace App\Tests\Registration;

use App\Identity\Participant;
use App\Registration\CancelRegistration;
use App\Registration\CreateRegistration;
use App\Registration\Repository\SeatLedger;
use App\Registration\SeatParticipant;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Process\InputStream;
use Symfony\Component\Process\Process;

#[TestDox('Конкурентная отмена и повторная запись на освободившееся место')]
final class ConcurrentCancellationTest extends KernelTestCase
{
    use RegistrationFixtures;

    #[TestDox('Повтор отмены и новая запись ждут commit: освобождение и версия применяются один раз')]
    public function testReleaseBecomesVisibleOnlyAfterCommit(): void
    {
        self::bootKernel();
        $this->db = self::getContainer()->get(Connection::class);
        $eventId = 'cancel-race-'.bin2hex(random_bytes(5));
        $email = $eventId.'@example.org';
        $authorId = $this->seedUser($email);
        $this->seedEvent($eventId, ['capacity' => 1, 'priceAmountMinor' => 100, 'priceCurrency' => 'RUB']);
        $group = self::getContainer()->get(CreateRegistration::class)->create($authorId, $email, $eventId, [new SeatParticipant('Первый', $email)], null);
        $seatId = $group->seats[0]->registrationId;
        $observer = DriverManager::getConnection($this->db->getParams(), $this->db->getConfiguration());
        $processes = [];

        try {
            $this->db->beginTransaction();
            $first = self::getContainer()->get(CancelRegistration::class)->cancel(
                new Participant($authorId, $email, ['ROLE_PARTICIPANT'], 'race', ''), $seatId,
            );
            self::assertSame(0, (new SeatLedger($this->db))->occupiedSeats($eventId));
            self::assertSame(1, (new SeatLedger($observer))->occupiedSeats($eventId), 'Другое соединение до commit ещё видит занятое место.');
            self::assertSame('pending_payment', $observer->fetchOne('SELECT status FROM registration WHERE id = ?', [$seatId]));
            self::assertSame(1, (int) $observer->fetchOne('SELECT payment_version FROM registration_group WHERE id = ?', [$group->groupId]));

            $commands = [
                [__DIR__.'/../Fixtures/cancellation-boundary.php', $seatId, $authorId, $email],
                [__DIR__.'/../Fixtures/registration-race.php', 'group', $eventId, $email, $email],
            ];
            foreach ($commands as $index => $arguments) {
                $input = new InputStream();
                $name = $eventId.'-'.$index;
                $process = new Process([PHP_BINARY, ...$arguments], dirname(__DIR__, 2), ['APP_ENV' => 'test', 'APP_DEBUG' => '1', 'REGISTRATION_RACE_NAME' => $name], $input, 15);
                $processes[] = $process;
                $process->start();
                self::assertTrue($process->waitUntil(static fn (string $type, string $output): bool => str_contains($output, 'READY')), $process->getErrorOutput());
                $input->write("GO\n");
                $input->close();
                $until = microtime(true) + 5;
                do {
                    if (0 === $index) {
                        self::assertSame(1, preg_match('/READY:(\d+)/', $process->getOutput(), $matches));
                        $blocked = (int) $this->db->fetchOne('SELECT cardinality(pg_blocking_pids(CAST(? AS integer)))', [(int) $matches[1]]);
                    } else {
                        $this->db->fetchOne('SELECT pg_stat_clear_snapshot()');
                        $blocked = (int) $this->db->fetchOne("SELECT count(*) FROM pg_stat_activity WHERE application_name = ? AND wait_event_type = 'Lock'", [$name]);
                    }
                    if ($blocked > 0 || !$process->isRunning()) {
                        break;
                    }
                    usleep(1000);
                } while (microtime(true) < $until);
                self::assertGreaterThan(0, $blocked, 'Запрос должен ждать незафиксированную отмену. '.$process->getOutput().$process->getErrorOutput());
            }
            $this->db->commit();
            foreach ($processes as $process) {
                self::assertSame(0, $process->wait(), $process->getErrorOutput());
            }
            self::assertSame(1, preg_match('/RESULT:([^\n]+)/', $processes[0]->getOutput(), $matches));
            $retry = json_decode($matches[1], true, 512, JSON_THROW_ON_ERROR);
            self::assertTrue($retry['accepted']);
            self::assertSame($first->cancellationId, $retry['cancellationId']);
            self::assertSame($first->cancelledAt->format('Y-m-d H:i:s.uP'), $retry['cancelledAt']);
            self::assertStringContainsString('OK:', $processes[1]->getOutput());
            self::assertSame(2, (int) $this->db->fetchOne('SELECT payment_version FROM registration_group WHERE id = ?', [$group->groupId]));
            self::assertSame(1, (int) $this->db->fetchOne('SELECT count(*) FROM registration_cancellation WHERE registration_id = ?', [$seatId]));
            self::assertSame(1, (int) $this->db->fetchOne("SELECT count(*) FROM registration_history WHERE registration_id = ? AND to_status = 'cancelled'", [$seatId]));
            self::assertSame(1, (new SeatLedger($observer))->occupiedSeats($eventId));
            self::assertSame(1, (int) $this->db->fetchOne("SELECT count(*) FROM registration WHERE event_id = ? AND normalized_email = ? AND status = 'pending_payment'", [$eventId, $email]));
        } finally {
            if ($this->db->isTransactionActive()) {
                $this->db->rollBack();
            }
            foreach ($processes as $process) {
                if ($process->isRunning()) {
                    $process->stop(0);
                }
            }
            $observer->close();
            self::getContainer()->get(EntityManagerInterface::class)->clear();
            $this->db->executeStatement('DELETE FROM registration_group WHERE event_id = ?', [$eventId]);
            $this->db->executeStatement('DELETE FROM event_content WHERE source_id = ?', [$eventId]);
            $this->db->executeStatement('DELETE FROM identity_user WHERE id = ?', [$authorId]);
            self::ensureKernelShutdown();
        }
    }
}
