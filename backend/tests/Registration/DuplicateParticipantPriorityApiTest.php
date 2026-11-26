<?php

declare(strict_types=1);

namespace App\Tests\Registration;

use App\Tests\Contract\ApiAssertions;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

#[TestDox('Приоритет дубликатов участников через реальный Symfony HTTP kernel')]
final class DuplicateParticipantPriorityApiTest extends WebTestCase
{
    use RegistrationFixtures;
    use ApiAssertions;

    private const FUTURE_OPEN = '2030-01-01 12:00:00+03:00';
    private const FUTURE_START = '2030-06-01 12:00:00+03:00';
    private const PAST_OPEN = '2020-01-01 12:00:00+03:00';
    private const PAST_START = '2020-06-01 12:00:00+03:00';

    private KernelBrowser $client;
    private string $eventId;
    private string $authorId;
    private string $token;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->client->disableReboot();
        $this->db = self::getContainer()->get(Connection::class);
        $this->db->beginTransaction();
        $this->eventId = 'duplicate-priority-'.bin2hex(random_bytes(5));
        [$this->authorId, $this->token] = $this->session('duplicate-priority-'.bin2hex(random_bytes(5)).'@example.org');
        $this->client->setServerParameter('HTTP_AUTHORIZATION', 'Bearer '.$this->token);
        $this->client->setServerParameter('REMOTE_ADDR', '198.51.100.42');
        self::getContainer()->get('limiter.registrations_source')->create('198.51.100.42')->reset();
        self::getContainer()->get('limiter.registrations_author')->create($this->authorId)->reset();
    }

    protected function tearDown(): void
    {
        if ($this->db->isTransactionActive()) {
            $this->db->rollBack();
        }
        parent::tearDown();
    }

    /**
     * @return iterable<string, array{array{capacity?: int, published?: bool, startsAt?: string, opensAt?: string, syncStatus?: string}, bool, bool}>
     */
    public static function duplicatePriorityCases(): iterable
    {
        yield 'zero capacity' => [['capacity' => 0], false, false];
        yield 'unpublished' => [['published' => false], false, false];
        yield 'future opening' => [['opensAt' => self::FUTURE_OPEN], false, false];
        yield 'already started' => [['startsAt' => self::PAST_START], false, false];
        yield 'syncStatus sync_conflict' => [['syncStatus' => 'sync_conflict'], false, false];
        yield 'missing event' => [[], true, false];
        yield 'conflicting already-used Idempotency-Key' => [[], false, true];
    }

    #[DataProvider('duplicatePriorityCases')]
    #[TestDox('Нормализованный дубликат email предшествует проверкам события и идемпотентности')]
    public function testDuplicateParticipantPrecedesBusinessChecks(array $overrides, bool $missingEvent, bool $usedKey): void
    {
        $eventId = $missingEvent ? 'missing-'.$this->eventId : $this->eventId;
        if (!$missingEvent) {
            $this->seedEvent($eventId, array_replace([
                'startsAt' => self::FUTURE_START,
                'opensAt' => self::PAST_OPEN,
            ], $overrides));
        }

        $key = 'duplicate-priority-'.bin2hex(random_bytes(8));
        if ($usedKey) {
            $this->post($this->uniqueBody($eventId), $key);
            $this->assertJsonResponse($this->client->getResponse(), 201, 'RegistrationResponse');
        }

        $baseline = $this->writeCounts($eventId);
        $this->post($this->duplicateBody($eventId), $key);

        $this->assertError(422, 'duplicate_participant');
        $this->assertWritesUnchanged($eventId, $baseline);
    }

    #[TestDox('Заявка с уникальными email при нулевой вместимости возвращает no_seats без записей в БД')]
    public function testUniqueEmailsWithZeroCapacityReturnNoSeatsWithoutWrites(): void
    {
        $this->seedEvent($this->eventId, [
            'capacity' => 0,
            'startsAt' => self::FUTURE_START,
            'opensAt' => self::PAST_OPEN,
        ]);
        $key = 'unique-zero-capacity-'.bin2hex(random_bytes(8));
        $baseline = $this->writeCounts($this->eventId);

        $this->post($this->uniqueBody($this->eventId), $key);

        $this->assertError(409, 'no_seats');
        $this->assertWritesUnchanged($this->eventId, $baseline);
    }

    #[TestDox('Гостевая заявка с дубликатами email возвращает 401 без записей в БД')]
    public function testGuestDuplicateEmailsReturnUnauthorizedWithoutWrites(): void
    {
        $this->seedEvent($this->eventId, [
            'startsAt' => self::FUTURE_START,
            'opensAt' => self::PAST_OPEN,
        ]);
        $this->client->setServerParameter('HTTP_AUTHORIZATION', '');
        $baseline = $this->writeCounts($this->eventId);

        $this->post($this->duplicateBody($this->eventId), 'guest-duplicate-'.bin2hex(random_bytes(8)));

        $this->assertError(401, 'unauthorized');
        self::assertSame('Bearer', $this->client->getResponse()->headers->get('WWW-Authenticate'));
        $this->assertWritesUnchanged($this->eventId, $baseline);
    }

    #[TestDox('Исчерпание лимита автора возвращает 429 даже для дубликатов email без записей в БД')]
    public function testExhaustedAuthorLimiterReturnsRateLimitedForDuplicatesWithoutWrites(): void
    {
        $this->seedEvent($this->eventId, [
            'startsAt' => self::FUTURE_START,
            'opensAt' => self::PAST_OPEN,
        ]);
        $key = 'throttled-duplicate-'.bin2hex(random_bytes(8));
        $body = $this->duplicateBody($this->eventId);
        $baseline = $this->writeCounts($this->eventId);

        foreach (range(1, 3) as $_) {
            $this->post($body, $key);
            $this->assertError(422, 'duplicate_participant');
            $this->assertWritesUnchanged($this->eventId, $baseline);
        }

        $this->post($body, $key);

        $this->assertError(429, 'rate_limited');
        self::assertGreaterThan(0, (int) $this->client->getResponse()->headers->get('Retry-After'));
        $this->assertWritesUnchanged($this->eventId, $baseline);
    }

    /** @return array{string, string} */
    private function session(string $email): array
    {
        $user = $this->seedUser($email);
        $token = bin2hex(random_bytes(24));
        $this->db->executeStatement("INSERT INTO identity_session(id, user_id, token_hash, expires_at) VALUES (gen_random_uuid(), ?, ?, clock_timestamp() + interval '1 hour')", [$user, hash('sha256', $token)]);

        return [$user, $token];
    }

    /** @param array<string, mixed> $body */
    private function post(array $body, string $key): void
    {
        $this->client->jsonRequest('POST', '/api/v1/registrations', $body, ['HTTP_IDEMPOTENCY_KEY' => $key]);
    }

    /** @return array{eventId: string, participants: list<array{name: string, email: string}>} */
    private function duplicateBody(string $eventId): array
    {
        return [
            'eventId' => $eventId,
            'participants' => [
                ['name' => 'Participant One', 'email' => 'duplicate@example.org'],
                ['name' => 'Participant Two', 'email' => '  DUPLICATE@EXAMPLE.ORG  '],
            ],
        ];
    }

    /** @return array{eventId: string, participants: list<array{name: string, email: string}>} */
    private function uniqueBody(string $eventId): array
    {
        return [
            'eventId' => $eventId,
            'participants' => [
                ['name' => 'Participant One', 'email' => 'first@example.org'],
                ['name' => 'Participant Two', 'email' => 'second@example.org'],
            ],
        ];
    }

    /** @return array{groups: int, seats: int, keys: int, emails: int} */
    private function writeCounts(string $eventId): array
    {
        return [
            'groups' => (int) $this->db->fetchOne('SELECT count(*) FROM registration_group WHERE event_id = ?', [$eventId]),
            'seats' => $this->countSeats($eventId),
            'keys' => (int) $this->db->fetchOne('SELECT count(*) FROM registration_request_key'),
            'emails' => (int) $this->db->fetchOne('SELECT count(*) FROM email_delivery WHERE payload::text LIKE ?', ['%'.$eventId.'%']),
        ];
    }

    /** @param array{groups: int, seats: int, keys: int, emails: int} $baseline */
    private function assertWritesUnchanged(string $eventId, array $baseline): void
    {
        self::assertSame($baseline, $this->writeCounts($eventId));
    }

    private function assertError(int $status, string $code): void
    {
        $this->assertJsonResponse($this->client->getResponse(), $status, 'ErrorResponse');
        $data = json_decode($this->client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame($code, $data['error']['code']);
    }
}
