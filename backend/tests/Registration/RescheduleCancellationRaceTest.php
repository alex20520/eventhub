<?php

declare(strict_types=1);

namespace App\Tests\Registration;

use App\Identity\Participant;
use App\Payment\Entity\Payment;
use App\Registration\CancelRegistration;
use App\Registration\Entity\Registration;
use App\Registration\Entity\RegistrationGroup;
use App\Registration\ReadCancellationFinancialState;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Process\InputStream;
use Symfony\Component\Process\Process;

#[TestDox('Перенос и отмена под общей блокировкой мероприятия')]
final class RescheduleCancellationRaceTest extends KernelTestCase
{
    use RegistrationFixtures;

    public static function orders(): iterable
    {
        foreach ([false => 'сначала отмена', true => 'сначала импорт'] as $importFirst => $order) {
            yield $order.' / перенос позже' => [(bool) $importFirst, 12, 48];
            yield $order.' / перенос раньше' => [(bool) $importFirst, 48, 12];
        }
    }

    #[DataProvider('orders')]
    public function testAcceptedDecisionSurvivesAndNewCancellationUsesCommittedMove(bool $importFirst, int $oldHours, int $newHours): void
    {
        self::bootKernel();
        $this->db = self::getContainer()->get(Connection::class);
        $manager = self::getContainer()->get(EntityManagerInterface::class);
        $eventId = 'reschedule-race-'.bin2hex(random_bytes(5));
        $email = $eventId.'@example.org';
        $author = $this->seedUser($email);
        $oldStart = new \DateTimeImmutable('+'.$oldHours.' hours');
        $newStart = new \DateTimeImmutable('+'.$newHours.' hours');
        $this->seedEvent($eventId, ['startsAt' => $oldStart->format(DATE_ATOM)]);
        $group = $this->seedGroup($eventId, $author);
        $firstSeat = $this->seedSeat($eventId, $email, $author, ['groupId' => $group]);
        $newSeat = $this->seedSeat($eventId, 'second-'.$email, $author, ['groupId' => $group]);
        $this->db->executeStatement("UPDATE registration SET price_amount_minor = 100, price_currency = 'RUB' WHERE group_id = ?", [$group]);
        $payment = Payment::offer(
            (string) $this->db->fetchOne('SELECT gen_random_uuid()'), $manager->find(RegistrationGroup::class, $group),
            1, 1, new \DateTimeImmutable('+10 minutes'), 'RUB', $eventId, '{}',
            array_map(fn (string $seat): array => [
                'id' => (string) $this->db->fetchOne('SELECT gen_random_uuid()'),
                'registration' => $manager->find(Registration::class, $seat), 'amountMinor' => 100,
            ], [$firstSeat, $newSeat]), new \DateTimeImmutable(),
        );
        $payment->applySignedSuccess('gateway-'.$eventId, new \DateTimeImmutable('-1 minute'), new \DateTimeImmutable(), new \DateTimeImmutable());
        $payment->markAccounted(new \DateTimeImmutable());
        $manager->persist($payment);
        $manager->flush();
        $user = new Participant($author, $email, ['ROLE_PARTICIPANT'], 'race', '');
        $cancel = self::getContainer()->get(CancelRegistration::class);
        $observer = DriverManager::getConnection($this->db->getParams(), $this->db->getConfiguration());
        $processes = [];

        try {
            if (!$importFirst) {
                $this->db->beginTransaction();
            }
            $first = $cancel->cancel($user, $firstSeat);
            $snapshot = $this->snapshot($firstSeat);
            $financial = $this->financial($firstSeat);
            $refunds = $this->refunds($firstSeat);
            self::assertSame($oldHours > 24 ? 'refund_pending' : 'no_refund', $financial->status);
            self::assertCount($oldHours > 24 ? 1 : 0, $refunds);

            [$import, $input] = $this->startProcess([
                __DIR__.'/../Fixtures/orm-concurrent-import.php', $eventId, 'Перенос', '2', $newStart->format(DATE_ATOM), 'Asia/Vladivostok',
                $importFirst ? 'hold' : '',
            ]);
            $processes[] = $import;
            if ($importFirst) {
                self::assertTrue($import->waitUntil(static fn (string $type, string $out): bool => str_contains($out, 'Imported: 1')), $import->getErrorOutput());
                self::assertSame(1, (int) $observer->fetchOne('SELECT source_version FROM event_content WHERE source_id = ?', [$eventId]), 'До commit импорт невидим другому соединению.');
                [$pending, $cancelInput] = $this->startProcess([__DIR__.'/../Fixtures/cancellation-boundary.php', $newSeat, $author, $email]);
                $processes[] = $pending;
                $cancelInput->close();
                $this->assertBlockedBy($pending, $import);
                $input->write("COMMIT\n");
                $input->close();
                self::assertSame(0, $import->wait(), $import->getErrorOutput());
                self::assertSame(0, $pending->wait(), $pending->getErrorOutput());
                self::assertStringContainsString('"accepted":true', $pending->getOutput());
            } else {
                $input->close();
                $this->assertBlockedBy($import);
                self::assertSame('confirmed', $observer->fetchOne('SELECT status FROM registration WHERE id = ?', [$firstSeat]), 'До commit отмена невидима другому соединению.');
                $this->db->commit();
            }
            self::assertSame(0, $import->wait(), $import->getErrorOutput());
            self::assertStringContainsString('Imported: 1', $import->getOutput());
            $manager->clear();
            if (!$importFirst) {
                $cancel->cancel($user, $newSeat);
            }
            self::assertSame(2, (int) $this->db->fetchOne('SELECT source_version FROM event_content WHERE source_id = ?', [$eventId]));
            self::assertSame($newStart->format('U'), (new \DateTimeImmutable($this->snapshot($newSeat)['starts_at_at_cancellation']))->format('U'));
            self::assertSame(2, (int) $this->snapshot($newSeat)['event_source_version']);
            self::assertSame($newHours > 24 ? 'refund_pending' : 'no_refund', $this->financial($newSeat)->status);
            $retry = $cancel->cancel($user, $firstSeat);
            self::assertEquals($first, $retry);
            self::assertSame($snapshot, $this->snapshot($firstSeat));
            self::assertEquals($financial, $this->financial($firstSeat));
            self::assertSame($refunds, $this->refunds($firstSeat));
            self::assertSame(2, (int) $this->db->fetchOne('SELECT count(*) FROM registration_cancellation WHERE registration_id IN (?, ?)', [$firstSeat, $newSeat]));
            self::assertSame(2, (int) $this->db->fetchOne("SELECT count(*) FROM registration_history WHERE registration_id IN (?, ?) AND to_status = 'cancelled'", [$firstSeat, $newSeat]));
            self::assertSame(1, (int) $this->db->fetchOne('SELECT count(*) FROM event_reschedule WHERE event_id = ?', [$eventId]));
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
            $manager->clear();
            $this->db->executeStatement('DELETE FROM email_delivery WHERE deduplication_key LIKE ?', ['event-reschedule:'.$eventId.':%']);
            $this->db->executeStatement('DELETE FROM refund WHERE payment_id = ?', [$payment->getId()]);
            $this->db->executeStatement('DELETE FROM payment WHERE id = ?', [$payment->getId()]);
            $this->db->executeStatement('DELETE FROM registration_group WHERE id = ?', [$group]);
            $this->db->executeStatement('DELETE FROM event_content WHERE source_id = ?', [$eventId]);
            $this->db->executeStatement('DELETE FROM identity_user WHERE id = ?', [$author]);
            self::ensureKernelShutdown();
        }
    }

    private function snapshot(string $seat): array
    {
        return $this->db->fetchAssociative('SELECT * FROM registration_cancellation WHERE registration_id = ?', [$seat]);
    }

    private function refunds(string $seat): array
    {
        return $this->db->fetchAllAssociative("SELECT *, encode(request_body, 'hex') AS request_body FROM refund WHERE registration_id = ? ORDER BY id", [$seat]);
    }

    private function financial(string $seat): object
    {
        return self::getContainer()->get(ReadCancellationFinancialState::class)->enrich([['registration_id' => $seat]])[0]['financial'];
    }

    private function startProcess(array $arguments): array
    {
        $input = new InputStream();
        $process = new Process([PHP_BINARY, ...$arguments], dirname(__DIR__, 2), ['APP_ENV' => 'test', 'APP_DEBUG' => '1'], $input, 15);
        $process->start();
        self::assertTrue($process->waitUntil(static fn (string $type, string $out): bool => str_contains($out, 'READY:')), $process->getErrorOutput());
        $input->write("GO\n");

        return [$process, $input];
    }

    private function assertBlockedBy(Process $waiting, ?Process $holder = null): void
    {
        self::assertSame(1, preg_match('/READY:(\d+)/', $waiting->getOutput(), $matches));
        $waitingPid = (int) $matches[1];
        $holderPid = (int) $this->db->fetchOne('SELECT pg_backend_pid()');
        if (null !== $holder) {
            self::assertSame(1, preg_match('/READY:(\d+)/', $holder->getOutput(), $matches));
            $holderPid = (int) $matches[1];
        }
        $until = microtime(true) + 5;
        do {
            $blocked = $this->db->fetchOne('SELECT CAST(? AS integer) = ANY(pg_blocking_pids(CAST(? AS integer)))', [$holderPid, $waitingPid]);
            if ($blocked || !$waiting->isRunning()) {
                break;
            }
            usleep(1000);
        } while (microtime(true) < $until);
        self::assertTrue((bool) $blocked, 'Операция должна ждать именно владельца общей блокировки. '.$waiting->getOutput().$waiting->getErrorOutput());
    }
}
