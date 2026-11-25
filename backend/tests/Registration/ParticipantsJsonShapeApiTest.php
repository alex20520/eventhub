<?php

declare(strict_types=1);

namespace App\Tests\Registration;

use App\Tests\Contract\ApiAssertions;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

#[TestDox('JSON-форма участников регистрации через реальный Symfony HTTP kernel')]
final class ParticipantsJsonShapeApiTest extends WebTestCase
{
    use RegistrationFixtures;
    use ApiAssertions;

    private KernelBrowser $client;
    private string $eventId;
    private string $authorId;
    private string $token;
    private string $idempotencyKey;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->client->disableReboot();
        $this->db = self::getContainer()->get(Connection::class);
        $this->db->beginTransaction();
        $this->eventId = 'participants-json-shape-'.bin2hex(random_bytes(5));
        $this->seedEvent($this->eventId, ['capacity' => 24]);
        [$this->authorId, $this->token] = $this->session('participants-json-shape-'.bin2hex(random_bytes(5)).'@example.org');
        $this->idempotencyKey = 'participants-json-shape-'.bin2hex(random_bytes(8));
        $this->client->setServerParameter('HTTP_AUTHORIZATION', 'Bearer '.$this->token);
        $this->client->setServerParameter('REMOTE_ADDR', '198.51.100.45');
        self::getContainer()->get('limiter.registrations_source')->create('198.51.100.45')->reset();
        self::getContainer()->get('limiter.registrations_author')->create($this->authorId)->reset();
    }

    protected function tearDown(): void
    {
        if ($this->db->isTransactionActive()) {
            $this->db->rollBack();
        }
        parent::tearDown();
    }

    /** @return iterable<string, array{string}> */
    public static function numericObjectParticipants(): iterable
    {
        yield 'один участник' => [
            '{"0":{"name":"Participant One","email":"participant-one@example.org"}}',
        ];
        yield 'два участника' => [
            '{"0":{"name":"Participant One","email":"participant-one@example.org"},"1":{"name":"Participant Two","email":"participant-two@example.org"}}',
        ];
    }

    #[DataProvider('numericObjectParticipants')]
    #[TestDox('Объект participants с числовыми ключами отклоняется без записей')]
    public function testNumericObjectParticipantsAreRejectedWithoutWrites(string $participants): void
    {
        $this->raw($this->body($participants), $this->idempotencyKey);

        $this->assertError(422, 'invalid_registration_request');
        $this->assertNoWrites();
    }

    #[TestDox('Настоящий JSON-массив participants принимается')]
    public function testJsonArrayParticipantsAreAccepted(): void
    {
        $participants = '[{"name":"Participant One","email":"participant-one@example.org"}]';

        $this->raw($this->body($participants), $this->idempotencyKey);

        $this->assertJsonResponse($this->client->getResponse(), 201, 'RegistrationResponse');
        self::assertSame(1, (int) $this->db->fetchOne(
            'SELECT count(*) FROM registration_group WHERE event_id = ?',
            [$this->eventId],
        ));
        self::assertSame(1, $this->countSeats($this->eventId));
    }

    #[TestDox('Гость получает 401 до проверки формы participants')]
    public function testGuestNumericObjectParticipantsAreUnauthorized(): void
    {
        $this->client->setServerParameter('HTTP_AUTHORIZATION', '');

        $this->raw(
            $this->body('{"0":{"name":"Participant One","email":"participant-one@example.org"}}'),
            $this->idempotencyKey,
        );

        $this->assertError(401, 'unauthorized');
        self::assertSame('Bearer', $this->client->getResponse()->headers->get('WWW-Authenticate'));
        $this->assertNoWrites();
    }

    #[TestDox('Исчерпанный лимит автора возвращает 429 и Retry-After до проверки формы participants')]
    public function testExhaustedAuthorLimiterPrecedesNumericObjectValidation(): void
    {
        $body = $this->body('{"0":{"name":"Participant One","email":"participant-one@example.org"}}');

        foreach (range(1, 3) as $_) {
            $this->raw($body, $this->idempotencyKey);
            $this->assertError(422, 'invalid_registration_request');
            $this->assertNoWrites();
        }

        $this->raw($body, $this->idempotencyKey);

        $this->assertError(429, 'rate_limited');
        self::assertGreaterThan(0, (int) $this->client->getResponse()->headers->get('Retry-After'));
        $this->assertNoWrites();
    }

    /** @return array{string, string} */
    private function session(string $email): array
    {
        $user = $this->seedUser($email);
        $token = bin2hex(random_bytes(24));
        $this->db->executeStatement("INSERT INTO identity_session(id, user_id, token_hash, expires_at) VALUES (gen_random_uuid(), ?, ?, clock_timestamp() + interval '1 hour')", [$user, hash('sha256', $token)]);

        return [$user, $token];
    }

    private function body(string $participants): string
    {
        return sprintf(
            '{"eventId":%s,"participants":%s}',
            json_encode($this->eventId, JSON_THROW_ON_ERROR),
            $participants,
        );
    }

    private function raw(string $body, string $key): void
    {
        $this->client->request(
            'POST',
            '/api/v1/registrations',
            server: ['CONTENT_TYPE' => 'application/json', 'HTTP_IDEMPOTENCY_KEY' => $key],
            content: $body,
        );
    }

    private function assertNoWrites(): void
    {
        self::assertSame([
            'groups' => 0,
            'seats' => 0,
            'key' => 0,
            'history' => 0,
            'emails' => 0,
        ], [
            'groups' => (int) $this->db->fetchOne(
                'SELECT count(*) FROM registration_group WHERE event_id = ?',
                [$this->eventId],
            ),
            'seats' => $this->countSeats($this->eventId),
            'key' => (int) $this->db->fetchOne(
                'SELECT count(*) FROM registration_request_key WHERE owner_id = ? AND idempotency_key = ?',
                [$this->authorId, $this->idempotencyKey],
            ),
            'history' => (int) $this->db->fetchOne(
                'SELECT count(*) FROM registration_history h
                   JOIN registration r ON r.id = h.registration_id WHERE r.event_id = ?',
                [$this->eventId],
            ),
            'emails' => (int) $this->db->fetchOne(
                'SELECT count(*) FROM email_delivery WHERE payload::text LIKE ?',
                ['%'.$this->eventId.'%'],
            ),
        ]);
    }

    private function assertError(int $status, string $code): void
    {
        $this->assertJsonResponse($this->client->getResponse(), $status, 'ErrorResponse');
        $data = json_decode($this->client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame($code, $data['error']['code']);
    }
}
