<?php

declare(strict_types=1);

namespace App\Tests\Registration;

use App\Tests\Contract\ApiAssertions;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Yaml\Yaml;

#[TestDox('Адресное приватное чтение собственного действующего места события')]
final class MyActiveEventRegistrationApiTest extends WebTestCase
{
    use RegistrationFixtures;
    use ApiAssertions;

    private KernelBrowser $client;
    private string $eventId;
    private string $email;
    private string $userId;
    private string $token;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->client->disableReboot();
        $this->db = self::getContainer()->get(Connection::class);
        $this->db->beginTransaction();
        $suffix = bin2hex(random_bytes(5));
        $this->eventId = 'own-active-'.$suffix;
        $this->email = 'active-'.$suffix.'@example.org';
        $this->seedEvent($this->eventId);
        $this->userId = $this->seedUser($this->email);
        $this->token = bin2hex(random_bytes(24));
        $this->db->executeStatement(
            "INSERT INTO identity_session(id, user_id, token_hash, expires_at) VALUES (gen_random_uuid(), ?, ?, clock_timestamp() + interval '1 hour')",
            [$this->userId, hash('sha256', $this->token)],
        );
    }

    protected function tearDown(): void
    {
        if ($this->db->isTransactionActive()) {
            $this->db->rollBack();
        }
        parent::tearDown();
    }

    public static function statuses(): iterable
    {
        yield 'подтверждено' => ['confirmed', null, true];
        yield 'действующая бронь' => ['pending_payment', '+10 minutes', true];
        yield 'точная граница срока' => ['pending_payment', 'now', false];
        yield 'истекло без фоновой обработки' => ['pending_payment', '-1 minute', false];
        yield 'отменено' => ['cancelled', null, false];
        yield 'истекло' => ['expired', '-1 minute', false];
    }

    #[DataProvider('statuses')]
    #[TestDox('Собственное место определяется по подтверждённому email и фактическому сроку без изменения БД')]
    public function testEffectiveStatus(string $status, ?string $deadline, bool $active): void
    {
        $author = $this->seedUser('colleague-author-'.bin2hex(random_bytes(5)).'@example.org');
        $seat = $this->seedSeat($this->eventId, strtoupper($this->email), $author, [
            'status' => $status,
            'holdCreatedAt' => null === $deadline ? null : new \DateTimeImmutable($deadline)->modify('-15 minutes')->format(\DateTimeInterface::ATOM),
            'holdExpiresAt' => null === $deadline ? null : new \DateTimeImmutable($deadline)->format(\DateTimeInterface::ATOM),
        ]);
        self::assertNull($this->db->fetchOne('SELECT participant_id FROM registration WHERE id = ?', [$seat]));
        $body = $this->read();
        self::assertSame(['registration'], array_keys($body));
        if ($active) {
            self::assertSame(['registrationId', 'status', 'holdExpiresAt', 'groupId'], array_keys($body['registration']));
            self::assertSame($this->db->fetchOne('SELECT group_id FROM registration WHERE id = ?', [$seat]), $body['registration']['groupId']);
            self::assertSame($seat, $body['registration']['registrationId']);
            self::assertSame($status, $body['registration']['status']);
        } else {
            self::assertNull($body['registration']);
        }
        self::assertSame($status, $this->db->fetchOne('SELECT status FROM registration WHERE id = ?', [$seat]), 'Чтение не изменяет место.');
    }

    #[TestDox('Авторство группы и привилегированные роли не создают собственное место')]
    public function testAuthorOnlyAndPrivilegedRolesHaveNoOwnSeat(): void
    {
        $this->seedSeat($this->eventId, 'colleague@example.org', $this->userId);
        $this->db->executeStatement('UPDATE identity_user SET roles = ? WHERE id = ?', ['["ROLE_PARTICIPANT","ROLE_ADMIN","ROLE_ORGANIZER"]', $this->userId]);
        self::assertSame(['registration' => null], $this->read());
        self::assertSame(['registration' => null], $this->read('unknown-event'));
    }

    #[TestDox('После отмены и истечения возвращается действующая повторная запись только запрошенного события')]
    public function testActiveReregistrationAfterCancelledAndExpiredHistory(): void
    {
        $this->seedSeat($this->eventId, $this->email, $this->userId, ['status' => 'cancelled']);
        $this->seedSeat($this->eventId, $this->email, $this->userId, ['status' => 'expired', 'holdCreatedAt' => '2019-12-31T23:45:00Z', 'holdExpiresAt' => '2020-01-01T00:00:00Z']);
        $seat = $this->seedSeat($this->eventId, $this->email, $this->userId);
        self::assertSame($seat, $this->read()['registration']['registrationId']);
        $otherEvent = $this->eventId.'-other';
        $this->seedEvent($otherEvent);
        self::assertSame(['registration' => null], $this->read($otherEvent));
    }

    #[TestDox('Без действующей сессии ответ 401 не кешируется')]
    public function testGuestUnknownAndExpiredSessionsArePrivateFailures(): void
    {
        foreach (['', 'unknown', $this->token] as $token) {
            if ($token === $this->token) {
                $this->db->executeStatement("UPDATE identity_session SET expires_at = clock_timestamp() - interval '1 second' WHERE user_id = ?", [$this->userId]);
            }
            $this->client->request('GET', '/api/v1/me/events/'.$this->eventId.'/registration', server: ['HTTP_AUTHORIZATION' => '' === $token ? '' : 'Bearer '.$token]);
            $this->assertJsonResponse($this->client->getResponse(), 401, 'ErrorResponse');
            self::assertStringContainsString('no-store', $this->client->getResponse()->headers->get('Cache-Control', ''));
        }
    }

    #[TestDox('Публичный ответ не раскрывает место, а приватный контракт требует только eventId и Bearer')]
    public function testPublicResponseRemainsAnonymousAndContractIsAddressed(): void
    {
        $seat = $this->seedSeat($this->eventId, $this->email, $this->userId);
        $this->read();
        $this->client->request('GET', '/api/v1/ru/events/'.$this->eventId, server: ['HTTP_AUTHORIZATION' => 'Bearer '.$this->token]);
        self::assertResponseIsSuccessful();
        $public = $this->client->getResponse()->getContent();
        self::assertStringNotContainsString($seat, $public);
        self::assertStringNotContainsString($this->email, $public);
        self::assertStringNotContainsString('registrationId', $public);
        $document = Yaml::parseFile(__DIR__.'/../../openapi/eventhub.yaml');
        $operation = $document['paths']['/api/v1/me/events/{eventId}/registration']['get'];
        self::assertSame('getMyActiveEventRegistration', $operation['operationId']);
        self::assertSame([['bearerAuth' => []]], $operation['security']);
        self::assertSame(['eventId'], array_column($operation['parameters'], 'name'));
    }

    private function read(?string $eventId = null): array
    {
        $this->client->request('GET', '/api/v1/me/events/'.rawurlencode($eventId ?? $this->eventId).'/registration', server: ['HTTP_AUTHORIZATION' => 'Bearer '.$this->token]);
        $response = $this->client->getResponse();
        $this->assertJsonResponse($response, 200, 'MyActiveEventRegistrationResponse');
        self::assertStringContainsString('no-store', $response->headers->get('Cache-Control', ''));

        return json_decode($response->getContent(), true, flags: JSON_THROW_ON_ERROR);
    }
}
