<?php

declare(strict_types=1);

namespace App\Tests\Management;

use App\Management\Repository\OccupancySummaryRepository;
use App\Tests\Contract\ApiAssertions;
use App\Tests\Registration\RegistrationFixtures;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Process\InputStream;
use Symfony\Component\Process\Process;

#[TestDox('Числовая сводка занятости сотрудников')]
final class EmployeeOccupancySummaryApiTest extends WebTestCase
{
    use RegistrationFixtures;
    use ApiAssertions;

    private const string FLAG = 'EMPLOYEE_OCCUPANCY_SUMMARY_ENABLED';
    private KernelBrowser $client;
    private string $eventId;
    private string $actor;
    private string $token;
    private array $originalEnv;
    private array $originalServer;
    private string|false $originalProcess;

    protected function setUp(): void
    {
        $this->originalEnv = array_intersect_key($_ENV, [self::FLAG => true]);
        $this->originalServer = array_intersect_key($_SERVER, [self::FLAG => true]);
        $this->originalProcess = getenv(self::FLAG);
        $_ENV[self::FLAG] = $_SERVER[self::FLAG] = 'true';
        putenv(self::FLAG.'=true');
        $this->client = self::createClient();
        $this->client->disableReboot();
        $this->db = self::getContainer()->get(Connection::class);
        $this->eventId = 'summary-'.bin2hex(random_bytes(8));
        $this->seedEvent($this->eventId);
        $this->actor = $this->seedUser($this->eventId.'@example.test');
        $this->db->update('identity_user', ['roles' => '["ROLE_ADMIN","ROLE_EMPLOYEE"]'], ['id' => $this->actor]);
        $this->token = bin2hex(random_bytes(32));
        $this->db->executeStatement("INSERT INTO identity_session(id,user_id,token_hash,expires_at)
            VALUES(gen_random_uuid(),?,?,now()+interval '1 hour')", [$this->actor, hash('sha256', $this->token)]);
    }

    protected function tearDown(): void
    {
        try {
            if (isset($this->db, $this->eventId)) {
                $this->db->delete('registration_group', ['event_id' => $this->eventId]);
                $this->db->delete('event_content', ['source_id' => $this->eventId]);
                $this->db->executeStatement('DELETE FROM email_delivery WHERE recipient_email LIKE ?', [$this->eventId.'%']);
                $this->db->executeStatement('DELETE FROM identity_user WHERE normalized_email LIKE ?', [$this->eventId.'%']);
            }
        } finally {
            parent::tearDown();
            unset($_ENV[self::FLAG], $_SERVER[self::FLAG]);
            $_ENV = array_replace($_ENV, $this->originalEnv);
            $_SERVER = array_replace($_SERVER, $this->originalServer);
            putenv(false === $this->originalProcess ? self::FLAG : self::FLAG.'='.$this->originalProcess);
        }
    }

    #[TestDox('Считает подтверждённые места и только действующие брони, не выдаёт персональные данные и ничего не изменяет')]
    public function testCountsPrivacyAndReadOnly(): void
    {
        $empty = $this->read();
        self::assertSame([0, 0, 0, 10, false], $this->counts($empty));
        $this->seedSeat($this->eventId, 'private@example.test', $this->actor);
        $this->seedSeat($this->eventId, 'held@example.test', $this->actor, [
            'status' => 'pending_payment', 'holdExpiresAt' => '2099-01-01T00:00:00Z',
        ]);
        $this->seedSeat($this->eventId, 'lapsed@example.test', $this->actor, [
            'status' => 'pending_payment', 'holdCreatedAt' => '2020-01-01T00:00:00Z', 'holdExpiresAt' => '2020-01-01T00:15:00Z',
        ]);
        foreach (['cancelled', 'expired'] as $status) {
            $this->seedSeat($this->eventId, $status.'@example.test', $this->actor, ['status' => $status]);
        }
        $before = $this->snapshot();
        $from = new \DateTimeImmutable((string) $this->db->fetchOne('SELECT clock_timestamp()'));
        $summary = $this->read();
        $until = new \DateTimeImmutable((string) $this->db->fetchOne('SELECT clock_timestamp()'));
        self::assertSame([1, 1, 2, 8, false], $this->counts($summary));
        self::assertSame($this->eventId, $summary['eventId']);
        self::assertSame(10, $summary['capacity']);
        $at = new \DateTimeImmutable($summary['calculatedAt']);
        self::assertGreaterThanOrEqual($from, $at);
        self::assertLessThanOrEqual($until, $at);
        self::assertSame($before, $this->snapshot());
    }

    #[TestDox('Превышение вместимости и сохранённый конфликт импорта обнуляют остаток без обрезания занятости')]
    public function testCapacityConflictAndRecovery(): void
    {
        $this->seedSeat($this->eventId, 'confirmed@example.test', $this->actor);
        $this->seedSeat($this->eventId, 'held@example.test', $this->actor, [
            'status' => 'pending_payment', 'holdExpiresAt' => '2099-01-01T00:00:00Z',
        ]);
        foreach ([[1, 'synced', 0, true], [10, 'sync_conflict', 0, true], [10, 'synced', 8, false]] as [$capacity, $status, $available, $conflict]) {
            $this->db->update('event_content', ['capacity' => $capacity, 'sync_status' => $status], ['source_id' => $this->eventId]);
            self::assertSame([1, 1, 2, $available, $conflict], $this->counts($this->read()));
            self::assertSame(2, $this->countSeats($this->eventId));
        }
    }

    #[DataProvider('expiryInstants')]
    #[TestDox('За микросекунду до срока бронь активна, ровно на сроке и после — исключена без worker')]
    public function testExactExpiryBoundary(string $offset, int $held): void
    {
        $deadline = new \DateTimeImmutable('2026-01-01T00:15:00.000000Z');
        $this->seedSeat($this->eventId, 'boundary@example.test', $this->actor, [
            'status' => 'pending_payment', 'holdCreatedAt' => '2026-01-01T00:00:00Z',
            'holdExpiresAt' => $deadline->format('Y-m-d H:i:s.uP'),
        ]);
        $before = $this->snapshot();
        $at = $deadline->modify($offset)->format('Y-m-d\TH:i:s.uP');
        $clock = DriverManager::getConnection(['wrapperClass' => SummaryClockConnection::class] + $this->db->getParams());
        $clock->instant = $at;
        self::getContainer()->set(OccupancySummaryRepository::class, new OccupancySummaryRepository($clock));
        try {
            $summary = $this->read();
            self::assertSame($at, $summary['calculatedAt']);
            self::assertSame([0, $held, $held, 10 - $held, false], $this->counts($summary));
            self::assertSame($before, $this->snapshot());
        } finally {
            $clock->close();
        }
    }

    public static function expiryInstants(): iterable
    {
        yield 'до срока' => ['-1 microsecond', 1];
        yield 'ровно срок' => ['+0 microseconds', 0];
        yield 'после срока' => ['+1 microsecond', 0];
    }

    #[TestDox('Каждый HTTP-ответ сохраняет единый снимок вместимости и счётчиков при конкурентном импорте и создании')]
    public function testConcurrentImportAndCreation(): void
    {
        $this->db->update('event_content', ['capacity' => 20], ['source_id' => $this->eventId]);
        $this->seedSeat($this->eventId, 'initial@example.test', $this->actor);
        $this->seedSeat($this->eventId, 'held@example.test', $this->actor, [
            'status' => 'pending_payment', 'holdExpiresAt' => '2099-01-01T00:00:00Z',
        ]);
        $input = new InputStream();
        $process = new Process([PHP_BINARY, __DIR__.'/employee-occupancy-race.php', $this->eventId],
            dirname(__DIR__, 2), ['APP_ENV' => 'test', 'APP_DEBUG' => '1'], $input, 20);
        try {
            $process->start();
            self::assertTrue($process->waitUntil(static fn (string $type, string $out): bool => str_contains($out, 'READY')));
            $this->assertConcurrentSnapshot($this->read());
            $input->write("GO\n");
            $input->close();
            $observed = [];
            do {
                $summary = $this->read();
                $this->assertConcurrentSnapshot($summary);
                $observed[] = $summary['occupiedSeats'];
                usleep(5000);
            } while ($process->isRunning());
            self::assertSame(0, $process->wait(), $process->getErrorOutput());
            self::assertNotEmpty(array_filter($observed, static fn (int $n): bool => $n > 2 && $n < 12), 'Чтение должно пересекаться с изменениями.');
            $final = $this->read();
            $this->assertConcurrentSnapshot($final);
            self::assertSame(12, $final['occupiedSeats']);
            self::assertStringContainsString('DONE:10', $process->getOutput());
        } finally {
            if ($process->isRunning()) {
                $process->stop();
            }
        }
    }

    #[TestDox('HTTP-метод применяет политику сотрудника до чтения сводки и повторно проверяет прежний токен')]
    public function testPolicyGuardsSummary(): void
    {
        $this->read();
        $this->db->update('identity_user', ['roles' => '["ROLE_ADMIN"]'], ['id' => $this->actor]);
        $this->client->request('GET', $this->path(), server: ['HTTP_AUTHORIZATION' => 'Bearer '.$this->token]);
        $this->assertJsonResponse($this->client->getResponse(), 403, 'ErrorResponse');
        self::assertSame('feature_access_denied', json_decode($this->client->getResponse()->getContent(), true)['error']['code']);
        $this->assertPrivate();
        $this->client->request('GET', $this->path());
        $this->assertJsonResponse($this->client->getResponse(), 401, 'ErrorResponse');
        $this->assertPrivate();
    }

    private function read(): array
    {
        $this->client->request('GET', $this->path(), server: ['HTTP_AUTHORIZATION' => 'Bearer '.$this->token]);
        $this->assertJsonResponse($this->client->getResponse(), 200, 'EmployeeOccupancySummary');
        $this->assertPrivate();
        $summary = json_decode($this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(['eventId', 'capacity', 'confirmedSeats', 'heldSeats', 'occupiedSeats', 'availableSeats', 'capacityConflict', 'calculatedAt'], array_keys($summary));
        self::assertSame($summary['confirmedSeats'] + $summary['heldSeats'], $summary['occupiedSeats']);

        return $summary;
    }

    private function path(): string
    {
        return '/api/v1/events/'.$this->eventId.'/occupancy-summary';
    }

    private function assertPrivate(): void
    {
        self::assertTrue($this->client->getResponse()->headers->hasCacheControlDirective('no-store'));
        self::assertTrue($this->client->getResponse()->headers->hasCacheControlDirective('private'));
    }

    private function counts(array $summary): array
    {
        return array_map(static fn (string $key): mixed => $summary[$key], ['confirmedSeats', 'heldSeats', 'occupiedSeats', 'availableSeats', 'capacityConflict']);
    }

    private function assertConcurrentSnapshot(array $summary): void
    {
        self::assertSame(1, $summary['heldSeats']);
        self::assertSame($summary['occupiedSeats'] * 10, $summary['capacity']);
        self::assertSame($summary['capacity'] - $summary['occupiedSeats'], $summary['availableSeats']);
        self::assertFalse($summary['capacityConflict']);
    }

    private function snapshot(): array
    {
        return [
            $this->db->fetchAllAssociative('SELECT * FROM registration WHERE event_id = ? ORDER BY id', [$this->eventId]),
            $this->db->fetchAllAssociative('SELECT * FROM registration_group WHERE event_id = ? ORDER BY id', [$this->eventId]),
            $this->db->fetchAllAssociative('SELECT h.* FROM registration_history h JOIN registration r ON r.id=h.registration_id WHERE r.event_id = ? ORDER BY h.id', [$this->eventId]),
            $this->db->fetchAllAssociative('SELECT * FROM event_content WHERE source_id = ?', [$this->eventId]),
        ];
    }
}

/** Подменяет только SQL-часы, чтобы HTTP-проверка исполнила настоящий запрос ровно на границе срока. */
final class SummaryClockConnection extends Connection
{
    public string $instant;

    public function fetchAssociative(string $query, array $params = [], array $types = []): array|false
    {
        return parent::fetchAssociative(str_replace('statement_timestamp()', 'CAST('.$this->quote($this->instant).' AS timestamptz)', $query), $params, $types);
    }
}
