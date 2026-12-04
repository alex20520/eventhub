<?php

declare(strict_types=1);

namespace App\Tests\Registration;

use App\Tests\Contract\ApiAssertions;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;

#[TestDox('Регистрация через реальный Symfony HTTP kernel')]
final class RegistrationApiTest extends WebTestCase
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
        $this->eventId = 'http-'.bin2hex(random_bytes(5));
        $this->seedEvent($this->eventId, ['capacity' => 24]);
        [$this->authorId, $this->token] = $this->session('http-author-'.bin2hex(random_bytes(5)).'@example.org');
        $this->client->setServerParameter('HTTP_AUTHORIZATION', 'Bearer '.$this->token);
        $this->client->setServerParameter('REMOTE_ADDR', '198.51.100.20');
        self::getContainer()->get('limiter.registrations_source')->create('198.51.100.20')->reset();
        self::getContainer()->get('limiter.registrations_source')->create('198.51.100.21')->reset();
    }

    protected function tearDown(): void
    {
        if ($this->db->isTransactionActive()) {
            $this->db->rollBack();
        }
        parent::tearDown();
    }

    #[TestDox('Повтор ключа возвращает исходный результат без новых мест и писем; изменение запроса вызывает конфликт')]
    public function testCreationAndStableReplay(): void
    {
        $body = $this->body();
        $this->client->jsonRequest('POST', '/api/v1/registrations', $body, ['HTTP_IDEMPOTENCY_KEY' => 'http-key']);
        $this->assertJsonResponse($this->client->getResponse(), 201, 'RegistrationResponse');
        $first = $this->data();
        $this->db->executeStatement("UPDATE registration SET status = 'cancelled' WHERE group_id = ?", [$first['groupId']]);
        $this->client->jsonRequest('POST', '/api/v1/registrations', $body, ['HTTP_IDEMPOTENCY_KEY' => 'http-key']);
        $this->assertJsonResponse($this->client->getResponse(), 200, 'RegistrationResponse');
        self::assertSame($first, $this->data());
        self::assertSame(1, $this->countSeats($this->eventId));
        self::assertSame(2, (int) $this->db->fetchOne('SELECT count(*) FROM email_delivery WHERE payload::text LIKE ?', ['%'.$this->eventId.'%']));
        $body['participants'][0]['name'] = 'Different';
        $this->client->jsonRequest('POST', '/api/v1/registrations', $body, ['HTTP_IDEMPOTENCY_KEY' => 'http-key']);
        $this->assertError(409, 'idempotency_key_conflict');
    }

    #[TestDox('Гостевой запрос с невалидным JSON возвращает 401 до разбора тела')]
    public function testGuestMalformedBodyIsUnauthorized(): void
    {
        $this->client->setServerParameter('HTTP_AUTHORIZATION', '');
        $this->raw('{');
        $this->assertError(401, 'unauthorized');
        self::assertSame('Bearer', $this->client->getResponse()->headers->get('WWW-Authenticate'));
    }

    public function testExplicitModeParticipatesInReplayKey(): void
    {
        $body = $this->body();
        $body['participants'][0]['email'] = $this->db->fetchOne('SELECT normalized_email FROM identity_user WHERE id = ?', [$this->authorId]);
        $body['registrationMode'] = 'group';
        $headers = ['HTTP_IDEMPOTENCY_KEY' => 'mode'];
        $this->client->jsonRequest('POST', '/api/v1/registrations', $body, $headers);
        self::assertResponseStatusCodeSame(201);
        self::assertSame('group', $this->db->fetchOne('SELECT registration_mode FROM registration_group WHERE id = ?', [$this->data()['groupId']]));
        $body['registrationMode'] = 'self';
        $this->client->jsonRequest('POST', '/api/v1/registrations', $body, $headers);
        $this->assertError(409, 'idempotency_key_conflict');
    }

    /** @return iterable<string, array{string}> */
    public static function invalidBodies(): iterable
    {
        yield 'self for colleague' => ['{"eventId":"EVENT","registrationMode":"self","participants":[{"name":"Name","email":"a@example.org"}]}'];
        yield 'null mode' => ['{"eventId":"EVENT","registrationMode":null,"participants":[{"name":"Name","email":"a@example.org"}]}'];
        yield 'broken JSON' => ['{'];
        yield 'list root' => ['[]'];
        yield 'wrong event type' => ['{"eventId":42,"participants":[{"name":"Name","email":"a@example.org"}]}'];
        yield 'missing event' => ['{"participants":[]}'];
        yield 'unknown root field' => ['{"eventId":"EVENT","participants":[{"name":"Name","email":"a@example.org"}],"extra":true}'];
        yield 'unknown nested field' => ['{"eventId":"EVENT","participants":[{"name":"Name","email":"a@example.org","extra":true}]}'];
        yield 'empty name' => ['{"eventId":"EVENT","participants":[{"name":"  ","email":"a@example.org"}]}'];
        yield 'bad email' => ['{"eventId":"EVENT","participants":[{"name":"Name","email":"not-email"}]}'];
        yield 'wrong nested type' => ['{"eventId":"EVENT","participants":[{"name":42,"email":"a@example.org"}]}'];
        yield 'null participant' => ['{"eventId":"EVENT","participants":[null]}'];
        yield 'empty list' => ['{"eventId":"EVENT","participants":[]}'];
        yield 'object instead of list' => ['{"eventId":"EVENT","participants":{"x":{"name":"Name","email":"a@example.org"}}}'];
        yield 'six participants' => [json_encode(['eventId' => 'EVENT', 'participants' => array_fill(0, 6, ['name' => 'Name', 'email' => 'a@example.org'])], JSON_THROW_ON_ERROR)];
    }

    #[DataProvider('invalidBodies')]
    #[TestDox('Невалидное тело возвращает 422 в общем формате без создания мест, групп и писем')]
    public function testInvalidPayloadHasCanonicalErrorAndNoWrites(string $body): void
    {
        $this->raw(str_replace('EVENT', $this->eventId, $body));
        $this->assertError(422, 'invalid_registration_request');
        self::assertSame(0, $this->countSeats($this->eventId));
        self::assertSame(0, (int) $this->db->fetchOne('SELECT count(*) FROM registration_group WHERE event_id = ?', [$this->eventId]));
        self::assertSame(0, (int) $this->db->fetchOne('SELECT count(*) FROM email_delivery WHERE payload::text LIKE ?', ['%'.$this->eventId.'%']));
    }

    #[TestDox('Невалидный запрос расходует одну попытку, а исчерпание лимита возвращает 429 до разбора JSON')]
    public function testInvalidRequestsConsumeExactlyOnceAndThrottlePrecedesJson(): void
    {
        foreach (range(1, 3) as $_) {
            $this->raw('{');
            $this->assertError(422, 'invalid_registration_request');
        }
        $this->raw('{');
        $this->assertError(429, 'rate_limited');
        self::assertGreaterThan(0, (int) $this->client->getResponse()->headers->get('Retry-After'));
        self::assertSame(0, $this->countSeats($this->eventId));
    }

    #[TestDox('После сброса лимита повтор ключа возвращает исходный результат регистрации')]
    public function testThrottledReplayResumesWithOriginalResult(): void
    {
        $body = $this->body();
        $headers = ['HTTP_IDEMPOTENCY_KEY' => 'resume'];
        $this->client->jsonRequest('POST', '/api/v1/registrations', $body, $headers);
        self::assertResponseStatusCodeSame(201);
        $first = $this->data();
        foreach (range(1, 2) as $_) {
            $this->raw('{');
        }
        $this->client->jsonRequest('POST', '/api/v1/registrations', $body, $headers);
        $this->assertError(429, 'rate_limited');
        $limiter = self::getContainer()->get('limiter.registrations_author');
        self::assertInstanceOf(RateLimiterFactoryInterface::class, $limiter);
        $limiter->create($this->authorId)->reset();
        $this->client->jsonRequest('POST', '/api/v1/registrations', $body, $headers);
        self::assertResponseStatusCodeSame(200);
        self::assertSame($first, $this->data());
    }

    #[TestDox('Превышение лимита представителя, нехватка мест и дубликаты email возвращают соответствующие ошибки')]
    public function testBusinessLimitsAndDuplicateEmail(): void
    {
        foreach (range(1, 4) as $i) {
            $this->seedSeat($this->eventId, 'occupied'.$i.'@example.org', $this->authorId);
        }
        $this->client->jsonRequest('POST', '/api/v1/registrations', $this->body(2));
        $this->assertError(409, 'representative_limit_exceeded');
        self::assertSame(['limit' => 5, 'remaining' => 1], $this->data()['error']['details']);
        $this->db->executeStatement('UPDATE event_content SET capacity = 5 WHERE source_id = ?', [$this->eventId]);
        $this->client->jsonRequest('POST', '/api/v1/registrations', $this->body(2));
        $this->assertError(409, 'no_seats');
        self::assertSame(['available' => 1], $this->data()['error']['details']);
        $body = $this->body(2);
        $body['participants'][1]['email'] = strtoupper($body['participants'][0]['email']).' ';
        $this->client->jsonRequest('POST', '/api/v1/registrations', $body);
        $this->assertError(422, 'duplicate_participant');
    }

    #[TestDox('Поддельные заголовки не обходят лимит прямого клиента; другой IP имеет отдельный лимит')]
    public function testForgedHeadersCannotChangeDirectSourceAndOtherSourceWorks(): void
    {
        foreach (range(1, 10) as $i) {
            [, $token] = $this->session('source'.$i.'-'.bin2hex(random_bytes(4)).'@example.org');
            $this->client->setServerParameter('HTTP_AUTHORIZATION', 'Bearer '.$token);
            $this->raw('{', ['HTTP_X_FORWARDED_FOR' => '203.0.113.'.$i, 'HTTP_FORWARDED' => 'for=203.0.113.'.$i]);
            $this->assertError(422, 'invalid_registration_request');
        }
        $this->client->setServerParameter('HTTP_AUTHORIZATION', 'Bearer '.$this->token);
        $this->raw('{', ['HTTP_X_FORWARDED_FOR' => '203.0.113.200']);
        $this->assertError(429, 'rate_limited');
        $this->client->setServerParameter('REMOTE_ADDR', '198.51.100.21');
        $this->client->jsonRequest('POST', '/api/v1/registrations', $this->body());
        self::assertResponseStatusCodeSame(201);
    }

    #[TestDox('За доверенным прокси лимит разделяется по X-Forwarded-For, а заголовок Forwarded игнорируется')]
    public function testTrustedProxyKeepsSourcesIndependentAndIgnoresForwarded(): void
    {
        $this->client->setServerParameter('REMOTE_ADDR', '192.0.2.1');
        $source = '203.0.113.10';
        self::getContainer()->get('limiter.registrations_source')->create($source)->reset();
        self::getContainer()->get('limiter.registrations_source')->create('203.0.113.20')->reset();
        foreach (range(1, 10) as $i) {
            [, $token] = $this->session('proxy'.$i.'-'.bin2hex(random_bytes(4)).'@example.org');
            $this->client->setServerParameter('HTTP_AUTHORIZATION', 'Bearer '.$token);
            $this->raw('{', ['HTTP_X_FORWARDED_FOR' => $source, 'HTTP_FORWARDED' => 'for=198.51.100.'.$i]);
            $this->assertError(422, 'invalid_registration_request');
        }
        $this->client->setServerParameter('HTTP_AUTHORIZATION', 'Bearer '.$this->token);
        $this->raw('{', ['HTTP_X_FORWARDED_FOR' => $source]);
        $this->assertError(429, 'rate_limited');
        $this->client->jsonRequest('POST', '/api/v1/registrations', $this->body(), ['HTTP_X_FORWARDED_FOR' => '203.0.113.20']);
        self::assertResponseStatusCodeSame(201);
    }

    /** @return array{string, string} */
    private function session(string $email): array
    {
        $user = $this->seedUser($email);
        $token = bin2hex(random_bytes(24));
        $this->db->executeStatement("INSERT INTO identity_session(id, user_id, token_hash, expires_at) VALUES (gen_random_uuid(), ?, ?, clock_timestamp() + interval '1 hour')", [$user, hash('sha256', $token)]);

        return [$user, $token];
    }

    /** @return array<string, mixed> */
    private function body(int $count = 1): array
    {
        return ['eventId' => $this->eventId, 'participants' => array_map(
            static fn (int $index): array => ['name' => 'Participant '.$index, 'email' => 'participant'.$index.'@example.org'], range(1, $count),
        )];
    }

    private function raw(string $body, array $headers = []): void
    {
        $this->client->request('POST', '/api/v1/registrations', server: ['CONTENT_TYPE' => 'application/json', ...$headers], content: $body);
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
