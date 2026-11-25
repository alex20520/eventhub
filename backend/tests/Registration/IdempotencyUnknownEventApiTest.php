<?php

declare(strict_types=1);

namespace App\Tests\Registration;

use App\Tests\Contract\ApiAssertions;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

#[TestDox('Идемпотентность регистрации при несуществующем событии')]
final class IdempotencyUnknownEventApiTest extends WebTestCase
{
    use RegistrationFixtures;
    use ApiAssertions;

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
        $this->eventId = 'idempotency-unknown-event-'.bin2hex(random_bytes(5));
        $this->seedEvent($this->eventId);
        [$this->authorId, $this->token] = $this->session('idempotency-unknown-event-'.bin2hex(random_bytes(5)).'@example.org');
        $this->client->setServerParameter('HTTP_AUTHORIZATION', 'Bearer '.$this->token);
        $this->client->setServerParameter('REMOTE_ADDR', '198.51.100.43');
        self::getContainer()->get('limiter.registrations_source')->create('198.51.100.43')->reset();
        self::getContainer()->get('limiter.registrations_author')->create($this->authorId)->reset();
    }

    protected function tearDown(): void
    {
        if ($this->db->isTransactionActive()) {
            $this->db->rollBack();
        }
        parent::tearDown();
    }

    #[TestDox('Использованный ключ даёт конфликт до проверки события, а свежий ключ — отсутствие события')]
    public function testUsedKeyConflictPrecedesUnknownEventAndPreservesOriginalRequest(): void
    {
        $key = 'idempotency-unknown-event-'.bin2hex(random_bytes(8));
        $body = $this->body($this->eventId);
        $this->post($body, $key);
        $this->assertJsonResponse($this->client->getResponse(), 201, 'RegistrationResponse');
        $originalBody = $this->client->getResponse()->getContent();
        self::assertIsString($originalBody);
        $original = $this->data();
        $originalState = $this->acceptedState($original['groupId'], $key);
        self::assertIsArray($originalState['group']);
        self::assertIsArray($originalState['key']);
        self::assertCount(1, $originalState['seats']);
        self::assertCount(2, $originalState['emails']);
        self::assertEquals(
            $original,
            json_decode((string) $originalState['key']['response_snapshot'], true, 512, JSON_THROW_ON_ERROR),
        );

        $this->post($this->body('missing-'.$this->eventId), $key);

        $this->assertError(409, 'idempotency_key_conflict');
        self::assertSame($originalState, $this->acceptedState($original['groupId'], $key));

        $this->post($this->body('missing-'.$this->eventId), 'fresh-'.bin2hex(random_bytes(8)));

        $this->assertError(404, 'event_not_found');

        self::getContainer()->get('limiter.registrations_author')->create($this->authorId)->reset();
        $this->post($body, $key);

        $this->assertJsonResponse($this->client->getResponse(), 200, 'RegistrationResponse');
        self::assertSame($originalBody, $this->client->getResponse()->getContent());
    }

    /** @return array{string, string} */
    private function session(string $email): array
    {
        $user = $this->seedUser($email);
        $token = bin2hex(random_bytes(24));
        $this->db->executeStatement("INSERT INTO identity_session(id, user_id, token_hash, expires_at) VALUES (gen_random_uuid(), ?, ?, clock_timestamp() + interval '1 hour')", [$user, hash('sha256', $token)]);

        return [$user, $token];
    }

    /** @return array{eventId: string, participants: list<array{name: string, email: string}>} */
    private function body(string $eventId): array
    {
        return [
            'eventId' => $eventId,
            'participants' => [
                ['name' => 'Participant '.$this->eventId, 'email' => 'participant-'.$this->eventId.'@example.org'],
            ],
        ];
    }

    /** @param array{eventId: string, participants: list<array{name: string, email: string}>} $body */
    private function post(array $body, string $key): void
    {
        $this->client->jsonRequest('POST', '/api/v1/registrations', $body, ['HTTP_IDEMPOTENCY_KEY' => $key]);
    }

    /**
     * @return array{
     *     group: array<string, mixed>|false,
     *     seats: list<array<string, mixed>>,
     *     key: array<string, mixed>|false,
     *     emails: list<array<string, mixed>>
     * }
     */
    private function acceptedState(string $groupId, string $key): array
    {
        return [
            'group' => $this->db->fetchAssociative('SELECT * FROM registration_group WHERE id = ?', [$groupId]),
            'seats' => $this->db->fetchAllAssociative('SELECT * FROM registration WHERE group_id = ? ORDER BY id', [$groupId]),
            'key' => $this->db->fetchAssociative(
                'SELECT * FROM registration_request_key WHERE owner_id = ? AND idempotency_key = ?',
                [$this->authorId, $key],
            ),
            'emails' => $this->db->fetchAllAssociative(
                'SELECT * FROM email_delivery WHERE payload::text LIKE ? ORDER BY id',
                ['%'.$this->eventId.'%'],
            ),
        ];
    }

    private function assertError(int $status, string $code): void
    {
        $this->assertJsonResponse($this->client->getResponse(), $status, 'ErrorResponse');
        self::assertSame($code, $this->data()['error']['code']);
    }

    /** @return array<string, mixed> */
    private function data(): array
    {
        return json_decode($this->client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
    }
}
