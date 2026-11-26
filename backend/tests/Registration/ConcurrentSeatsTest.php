<?php

declare(strict_types=1);

namespace App\Tests\Registration;

use App\Registration\CreateRegistration;
use App\Registration\RepresentativeLimit;
use App\Registration\SeatParticipant;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Process\InputStream;
use Symfony\Component\Process\Process;

#[TestDox('Конкурентные заявки на места в PostgreSQL')]
final class ConcurrentSeatsTest extends KernelTestCase
{
    use RegistrationFixtures;

    private string $sourceId;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->db = self::getContainer()->get(Connection::class);
        // Данные пишутся без откатываемой транзакции: их видят отдельные процессы гонки.
        $this->sourceId = 'race-'.bin2hex(random_bytes(6));
    }

    protected function tearDown(): void
    {
        $this->purge($this->sourceId);
        self::ensureKernelShutdown();
    }

    #[TestDox('Две заявки претендуют на последнее место: место получает ровно одна')]
    public function testLastSeatIsTakenByExactlyOneConcurrentRequest(): void
    {
        $this->seedEvent($this->sourceId, ['capacity' => 1]);
        $emails = ['race-a-'.bin2hex(random_bytes(4)).'@example.org', 'race-b-'.bin2hex(random_bytes(4)).'@example.org'];

        $outputs = $this->race(array_map(
            fn (string $email): array => ['seat', $this->sourceId, $email],
            $emails,
        ));

        $accepted = array_values(array_filter($outputs, static fn (string $out): bool => str_starts_with($out, 'OK:')));
        $rejected = array_values(array_filter($outputs, static fn (string $out): bool => str_starts_with($out, 'REJECTED:')));

        self::assertCount(1, $accepted, "Одно место не могли занять две заявки: ".json_encode($outputs));
        self::assertCount(1, $rejected);
        self::assertSame('REJECTED:no_seats', $rejected[0]);
        self::assertSame(1, $this->countSeats($this->sourceId));
        self::assertSame(0, $this->countSeats($this->sourceId, 'expired'));
    }

    #[TestDox('Уменьшение вместимости во время заявки не оставляет занятых мест больше вместимости')]
    public function testCapacityReductionRacesWithRegistration(): void
    {
        $this->seedEvent($this->sourceId, ['capacity' => 3]);
        $author = $this->seedUser('race-author@example.org');
        $create = self::getContainer()->get(CreateRegistration::class);
        foreach (['race-1-'.bin2hex(random_bytes(4)).'@example.org', 'race-2-'.bin2hex(random_bytes(4)).'@example.org'] as $email) {
            $create->create($author, 'race-author@example.org', $this->sourceId, [new SeatParticipant('Участник', $email)], null);
        }

        $outputs = $this->race([
            ['capacity', $this->sourceId, '1'],
            ['seat', $this->sourceId, 'race-3-'.bin2hex(random_bytes(4)).'@example.org'],
        ]);

        $capacity = (int) $this->db->fetchOne('SELECT capacity FROM event_content WHERE source_id = ?', [$this->sourceId]);
        $occupied = (int) $this->db->fetchOne(
            "SELECT count(*) FROM registration WHERE event_id = ? AND status IN ('confirmed', 'pending_payment')",
            [$this->sourceId],
        );
        $syncStatus = (string) $this->db->fetchOne('SELECT sync_status FROM event_content WHERE source_id = ?', [$this->sourceId]);

        self::assertSame(1, $capacity, 'Источник уменьшил вместимость');
        self::assertGreaterThanOrEqual(2, $occupied);
        self::assertLessThanOrEqual(3, $occupied);
        self::assertSame(
            'sync_conflict',
            $syncStatus,
            'Вместимость ниже занятой помечается конфликтом независимо от порядка: '.json_encode($outputs),
        );
        self::assertMatchesRegularExpression(
            '/^(OK:|REJECTED:capacity_conflict$)/',
            $outputs[1],
            'Заявка либо принята до импорта, либо отклонена как конфликт вместимости',
        );
    }

    #[TestDox('Несколько одновременных заявок одного представителя не превышают лимита в пять мест')]
    public function testConcurrentApplicationsRespectRepresentativeLimit(): void
    {
        $this->seedEvent($this->sourceId, ['capacity' => 50]);
        $author = 'race-limit-'.bin2hex(random_bytes(4)).'@example.org';

        $sourceId = $this->sourceId;
        $outputs = $this->race(array_map(
            static fn (int $index): array => [
                'group',
                $sourceId,
                $author,
                sprintf('race-p%d-%s@example.org', $index, bin2hex(random_bytes(4))),
            ],
            range(0, 7),
        ));

        $accepted = array_values(array_filter($outputs, static fn (string $out): bool => str_starts_with($out, 'OK:')));
        $rejected = array_values(array_filter($outputs, static fn (string $out): bool => str_starts_with($out, 'REJECTED:')));

        self::assertCount(RepresentativeLimit::MAX_SEATS, $accepted, json_encode($outputs));
        self::assertCount(3, $rejected);
        foreach ($rejected as $output) {
            self::assertSame('REJECTED:representative_limit_exceeded', $output);
        }
        self::assertSame(RepresentativeLimit::MAX_SEATS, $this->countSeats($this->sourceId));
    }

    #[TestDox('Одновременные повторы заявки создают одну регистрацию и один набор писем')]
    public function testConcurrentReplayCreatesOnlyOneGroupAndOneSetOfEmails(): void
    {
        $this->seedEvent($this->sourceId);
        $author = 'race-repeat-'.bin2hex(random_bytes(4)).'@example.org';
        $outputs = $this->race([
            ['group', $this->sourceId, $author, 'race-replay@example.org', 'same-key'],
            ['group', $this->sourceId, $author, 'race-replay@example.org', 'same-key'],
        ]);
        self::assertSame($outputs[0], $outputs[1]);
        self::assertStringStartsWith('OK:', $outputs[0]);
        self::assertSame(1, $this->countSeats($this->sourceId));
        self::assertSame(2, (int) $this->db->fetchOne('SELECT count(*) FROM email_delivery WHERE payload::text LIKE ?', ['%'.$this->sourceId.'%']));
    }

    #[TestDox('После ожидания импорта оба письма получают название и время из новой версии события')]
    public function testEmailSnapshotsUseEventVersionAfterLockWait(): void
    {
        $this->seedEvent($this->sourceId);
        $newStart = new \DateTimeImmutable('+45 days');
        $newStart = $newStart->setTime(11, 30);
        $out = $this->race(
            [['seat', $this->sourceId, $this->sourceId.'@example.org']],
            function () use ($newStart): void {
                $this->db->executeStatement(
                    'UPDATE event_content SET source_version = 2, title = ?, starts_at = ? WHERE source_id = ?',
                    ['Новое название', $newStart->format('c'), $this->sourceId],
                );
                $this->db->executeStatement(
                    "UPDATE event_translation SET title = ? WHERE event_id = ? AND locale = 'ru'",
                    ['Новое название', $this->sourceId],
                );
            },
        );

        self::assertStringStartsWith('OK:', $out[0]);
        $snapshots = $this->db->fetchFirstColumn("SELECT payload FROM email_delivery WHERE payload->>'event_id' = ?", [$this->sourceId]);
        self::assertCount(2, $snapshots);
        foreach ($snapshots as $snapshot) {
            $payload = json_decode($snapshot, true, 512, JSON_THROW_ON_ERROR);
            self::assertSame('Новое название', $payload['event_title']);
            self::assertEquals($newStart, new \DateTimeImmutable($payload['starts_at']));
        }
    }

    #[TestDox('Одинаковый ключ для разных событий приводит к конфликту и полному откату проигравшей заявки')]
    public function testConcurrentKeyAcrossEventsRollsBackLoser(): void
    {
        $otherEvent = $this->sourceId.'-other';
        $this->seedEvent($this->sourceId);
        $this->seedEvent($otherEvent);
        $author = 'race-key-'.bin2hex(random_bytes(4)).'@example.org';
        $this->seedUser($author);
        try {
            $outputs = $this->race([
                ['group', $this->sourceId, $author, 'race-key-a@example.org', 'cross-event'],
                ['group', $otherEvent, $author, 'race-key-b@example.org', 'cross-event'],
            ], waitForKeyInsert: true);
            self::assertCount(1, array_filter($outputs, static fn (string $out): bool => str_starts_with($out, 'OK:')));
            self::assertContains('REJECTED:idempotency_key_conflict', $outputs);
            self::assertSame(1, $this->countSeats($this->sourceId) + $this->countSeats($otherEvent));
            self::assertSame(1, (int) $this->db->fetchOne('SELECT count(*) FROM registration_group WHERE event_id IN (?, ?)', [$this->sourceId, $otherEvent]));
            self::assertSame(2, (int) $this->db->fetchOne('SELECT count(*) FROM email_delivery WHERE payload::text LIKE ?', ['%'.$this->sourceId.'%']));
        } finally {
            $this->purge($otherEvent, false);
        }
    }

    /** @return iterable<string, array{string}> */
    public static function waitingBoundaries(): iterable
    {
        foreach (['opening', 'paid_cutoff', 'start', 'expiry'] as $boundary) {
            yield $boundary => [$boundary];
        }
    }

    #[DataProvider('waitingBoundaries')]
    #[TestDox('Время приёма заявки определяется после ожидания блокировки с учётом пересечённой временной границы')]
    public function testAcceptanceTimeIsAcquiredAfterActualLockWait(string $boundary): void
    {
        $paid = 'start' !== $boundary;
        $this->seedEvent($this->sourceId, ['capacity' => 1, 'priceAmountMinor' => $paid ? 100 : null, 'priceCurrency' => $paid ? 'RUB' : null]);
        $author = 'race-wait-'.bin2hex(random_bytes(4)).'@example.org';
        $authorId = $this->seedUser($author);
        $boundaryAt = new \DateTimeImmutable($this->db->fetchOne("SELECT date_trunc('second', clock_timestamp()) + interval '3 seconds'"));
        $at = $boundaryAt->format('c');
        if ('opening' === $boundary) {
            $this->db->executeStatement('UPDATE event_content SET registration_opens_at = ? WHERE source_id = ?', [$at, $this->sourceId]);
        } elseif ('paid_cutoff' === $boundary) {
            $this->db->executeStatement("UPDATE event_content SET starts_at = CAST(? AS timestamptz) + interval '15 minutes' WHERE source_id = ?", [$at, $this->sourceId]);
        } elseif ('start' === $boundary) {
            $this->db->executeStatement('UPDATE event_content SET starts_at = ? WHERE source_id = ?', [$at, $this->sourceId]);
        } else {
            $this->seedSeat($this->sourceId, 'race-wait@example.org', $authorId, ['status' => 'pending_payment', 'holdExpiresAt' => $at]);
        }

        $this->db->beginTransaction();
        $this->db->fetchOne('SELECT source_id FROM event_content WHERE source_id = ? FOR UPDATE', [$this->sourceId]);
        $input = new InputStream();
        $application = 'wait-'.bin2hex(random_bytes(5));
        $process = new Process(
            [PHP_BINARY, __DIR__.'/../Fixtures/registration-race.php', 'group', $this->sourceId, $author, 'race-wait@example.org'],
            dirname(__DIR__, 2), ['APP_ENV' => 'test', 'APP_DEBUG' => '1', 'REGISTRATION_RACE_NAME' => $application], $input, 20,
        );
        try {
            $process->start();
            self::assertTrue($process->waitUntil(static fn (string $type, string $out): bool => str_contains($out, 'READY')), $process->getErrorOutput());
            $input->write("GO\n");
            $input->close();
            $until = microtime(true) + 5;
            do {
                $process->isRunning();
                $this->db->fetchOne('SELECT pg_stat_clear_snapshot()');
                $waiting = (int) $this->db->fetchOne("SELECT count(*) FROM pg_stat_activity WHERE application_name = ? AND wait_event_type = 'Lock'", [$application]);
                if (1 === $waiting) {
                    break;
                }
                usleep(10000);
            } while (microtime(true) < $until);
            self::assertSame(1, $waiting, 'The independent connection must really wait for the event row. '.$process->getOutput().' '.$process->getErrorOutput());
            self::assertLessThan($boundaryAt, new \DateTimeImmutable($this->db->fetchOne('SELECT clock_timestamp()')));
            while (new \DateTimeImmutable($this->db->fetchOne('SELECT clock_timestamp()')) < $boundaryAt) {
                usleep(20000);
            }
            $this->db->commit();
            self::assertSame(0, $process->wait(), $process->getErrorOutput());
            $output = $process->getOutput();
            if (in_array($boundary, ['paid_cutoff', 'start'], true)) {
                self::assertStringContainsString('REJECTED:registration_closed', $output);
                self::assertSame(0, $this->countSeats($this->sourceId));
            } else {
                self::assertStringContainsString('OK:', $output);
                $row = $this->db->fetchAssociative("SELECT hold_created_at, hold_expires_at FROM registration WHERE event_id = ? AND status = 'pending_payment'", [$this->sourceId]);
                $accepted = new \DateTimeImmutable($row['hold_created_at']);
                self::assertGreaterThanOrEqual($boundaryAt, $accepted);
                self::assertSame('000000', $accepted->format('u'));
                self::assertSame(900, (new \DateTimeImmutable($row['hold_expires_at']))->getTimestamp() - $accepted->getTimestamp());
                if ('expiry' === $boundary) {
                    self::assertSame(1, $this->countSeats($this->sourceId, 'expired'));
                }
            }
        } finally {
            if ($this->db->isTransactionActive()) {
                $this->db->rollBack();
            }
            if ($process->isRunning()) {
                $process->stop();
            }
        }
    }

    /**
     * Запускает процессы-участники и отпускает их одним барьером.
     *
     * @param list<list<string>> $arguments
     * @return list<string> последняя строка вывода каждого процесса
     */
    private function race(array $arguments, ?\Closure $whileLocked = null, bool $waitForKeyInsert = false): array
    {
        $processes = [];
        $inputs = [];
        $names = [];

        try {
            foreach ($arguments as $argument) {
                $name = 'race-'.bin2hex(random_bytes(5));
                $names[] = $name;
                $input = new InputStream();
                $process = new Process(
                    [PHP_BINARY, __DIR__.'/../Fixtures/registration-race.php', ...$argument],
                    dirname(__DIR__, 2),
                    ['APP_ENV' => 'test', 'APP_DEBUG' => '1', 'REGISTRATION_RACE_NAME' => $name],
                    $input,
                    30,
                );
                $inputs[] = $input;
                $processes[] = $process;
                $process->start();
            }

            foreach ($processes as $process) {
                self::assertTrue(
                    $process->waitUntil(static fn (string $type, string $output): bool => str_contains($output, 'READY')),
                    $process->getErrorOutput(),
                );
            }
            $this->db->beginTransaction();
            if ($waitForKeyInsert) {
                // Чтение ключа разрешено; обе вставки ждут снятия блокировки.
                $this->db->executeStatement('LOCK TABLE registration_request_key IN SHARE MODE');
            } else {
                $eventIds = array_unique(array_column($arguments, 1));
                sort($eventIds, SORT_STRING);
                foreach ($eventIds as $eventId) {
                    $this->db->fetchOne('SELECT source_id FROM event_content WHERE source_id = ? FOR UPDATE', [$eventId]);
                }
            }
            $whileLocked?->__invoke();
            foreach ($inputs as $input) {
                $input->write("GO\n");
                $input->close();
            }
            $until = microtime(true) + 10;
            do {
                foreach ($processes as $process) {
                    $process->isRunning();
                }
                $this->db->fetchOne('SELECT pg_stat_clear_snapshot()');
                $waiting = (int) $this->db->fetchOne(
                    $waitForKeyInsert
                        ? "SELECT count(*) FROM pg_stat_activity a JOIN pg_locks l USING (pid)
                           WHERE a.application_name IN (?) AND l.relation = 'registration_request_key'::regclass
                           AND l.mode = 'RowExclusiveLock' AND NOT l.granted"
                        : "SELECT count(*) FROM pg_stat_activity WHERE application_name IN (?) AND wait_event_type = 'Lock'",
                    [$names], [\Doctrine\DBAL\ArrayParameterType::STRING],
                );
                if (count($processes) === $waiting) {
                    break;
                }
                usleep(10000);
            } while (microtime(true) < $until);
            self::assertSame(count($processes), $waiting, 'Все соединения должны одновременно ждать заданную блокировку.');
            $this->db->commit();

            $outputs = [];
            foreach ($processes as $process) {
                self::assertSame(0, $process->wait(), $process->getErrorOutput());
                $lines = array_values(array_filter(explode("\n", trim($process->getOutput()))));
                $outputs[] = (string) end($lines);
            }

            return $outputs;
        } finally {
            if ($this->db->isTransactionActive()) {
                $this->db->rollBack();
            }
            foreach ($processes as $process) {
                if ($process->isRunning()) {
                    $process->stop();
                }
            }
        }
    }

    private function purge(string $sourceId, bool $users = true): void
    {
        foreach ([
            'DELETE FROM registration WHERE event_id = ?',
            'DELETE FROM registration_group WHERE event_id = ?',
            'DELETE FROM event_content WHERE source_id = ?',
        ] as $sql) {
            $this->db->executeStatement($sql, [$sourceId]);
        }
        $this->db->executeStatement('DELETE FROM email_delivery WHERE payload::text LIKE ?', ['%'.$sourceId.'%']);
        if ($users) {
            $this->db->executeStatement("DELETE FROM identity_user WHERE normalized_email LIKE 'race-%'");
        }
    }
}
