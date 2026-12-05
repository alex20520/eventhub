<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Event\ImportEvent;
use App\Event\Integration\Bitrix\BitrixEventSource;
use App\Event\SyncEvents;
use App\Tests\Contract\ApiAssertions;
use App\Tests\Registration\RegistrationFixtures;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

#[TestDox('Рабочий доступ по актуальным серверным ролям и назначениям')]
final class ManagementAccessApiTest extends WebTestCase
{
    use ApiAssertions;
    use RegistrationFixtures;

    private KernelBrowser $client;
    private string $event;
    private string $seat;
    private string $email;
    private array $actors = [];

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->client->disableReboot();
        $this->db = self::getContainer()->get(Connection::class);
        $this->event = 'access-'.bin2hex(random_bytes(8));
        foreach (['first' => ['ROLE_ORGANIZER'], 'second' => ['ROLE_ORGANIZER'], 'admin' => ['ROLE_ADMIN'], 'participant' => []] as $name => $roles) {
            $user = $this->seedUser("$name-{$this->event}@example.test");
            $token = bin2hex(random_bytes(32));
            $source = in_array($name, ['first', 'second'], true) ? (string) random_int(1000000000, PHP_INT_MAX) : null;
            $this->db->update('identity_user', ['roles' => json_encode($roles), 'organizer_source_id' => $source], ['id' => $user]);
            $this->db->executeStatement("INSERT INTO identity_session (id, user_id, token_hash, expires_at)
                VALUES (gen_random_uuid(), ?, ?, clock_timestamp() + interval '1 hour')", [$user, hash('sha256', $token)]);
            $this->actors[$name] = ['id' => $user, 'token' => $token, 'source' => $source];
        }
        $this->import(1, $this->actors['first']['source']);
        $this->email = "seat-{$this->event}@example.test";
        $this->seat = $this->seedSeat($this->event, $this->email, $this->actors['participant']['id']);
    }

    protected function tearDown(): void
    {
        try {
            if (isset($this->db, $this->event)) {
                foreach (['export_audit', 'registration', 'registration_group'] as $table) {
                    $this->db->delete($table, ['event_id' => $this->event]);
                }
                $this->db->delete('event_content', ['source_id' => $this->event]);
                foreach ($this->actors as $actor) {
                    $this->db->delete('identity_user', ['id' => $actor['id']]);
                }
            }
        } finally {
            parent::tearDown();
        }
    }

    #[TestDox('Без сессии, с неверным, истёкшим или отозванным токеном все рабочие методы возвращают 401 JSON без файла')]
    public function testEveryManagementRouteRequiresAValidSession(): void
    {
        foreach ([null, 'invalid', 'expired', 'revoked'] as $session) {
            $token = $session;
            if (in_array($session, ['expired', 'revoked'], true)) {
                $token = $this->actors['admin']['token'];
                $this->db->executeStatement("UPDATE identity_session SET expires_at = clock_timestamp() + interval '1 hour', revoked_at = NULL WHERE user_id = ?", [$this->actors['admin']['id']]);
                $this->db->executeStatement('UPDATE identity_session SET '.('expired' === $session ? "expires_at = clock_timestamp() - interval '1 second'" : 'revoked_at = clock_timestamp()').' WHERE user_id = ?', [$this->actors['admin']['id']]);
            }
            $this->client->setServerParameter('HTTP_AUTHORIZATION', null === $token ? '' : 'Bearer '.$token);
            foreach ($this->routes() as $path) {
                $this->assertError($path, 401, 'unauthorized');
                self::assertResponseHeaderSame('WWW-Authenticate', 'Bearer');
            }
        }
    }

    #[TestDox('Чужое событие, отсутствие роли или связи и подмена полномочий не выдают данные и CSV; административные методы требуют администратора')]
    public function testRoleMappingAndClientClaimsCannotGrantAccess(): void
    {
        $this->login('second');
        $this->assertEventAccess(false);
        $this->client->setServerParameter('HTTP_X_ROLE', 'ROLE_ADMIN');
        $this->client->setServerParameter('HTTP_X_ORGANIZER_ID', $this->actors['first']['source']);
        foreach ($this->routes() as $path) {
            if ('/api/v1/organizer/events' === $path) {
                continue;
            }
            $this->assertError($path.'?role=ROLE_ADMIN&organizerId='.$this->actors['first']['source'], 403, 'forbidden');
        }
        $this->login('first');
        foreach ($this->routes() as $path) {
            if (str_contains($path, '/admin/')) {
                $this->assertError($path, 403, 'forbidden');
            }
        }
        $this->db->update('identity_user', ['organizer_source_id' => null], ['id' => $this->actors['first']['id']]);
        $this->assertEventAccess(false);
        $this->db->update('identity_user', ['organizer_source_id' => $this->actors['first']['source']], ['id' => $this->actors['participant']['id']]);
        $this->login('participant');
        foreach ($this->routes() as $path) {
            $this->assertError($path, 403, 'forbidden');
        }
        $this->login('admin');
        foreach ($this->routes() as $path) {
            if (str_contains($path, '/organizer/')) {
                $this->assertError($path, 403, 'forbidden');
            } elseif (str_ends_with($path, '/export')) {
                $this->assertCsv($path);
            } else {
                $this->client->request('GET', $path);
                self::assertResponseIsSuccessful();
            }
        }
    }

    #[TestDox('Роль и доступ к событию проверяются до параметров; неизвестное событие для подходящей роли даёт 404')]
    public function testEventAccessPrecedesQueryValidation(): void
    {
        foreach (['first' => 'organizer', 'admin' => 'admin'] as $actor => $scope) {
            $this->login($actor);
            foreach (['', '/export'] as $suffix) {
                $this->assertError("/api/v1/$scope/events/unknown-{$this->event}/participants$suffix", 404, 'event_not_found');
                $this->assertError("/api/v1/$scope/events/unknown-{$this->event}/participants$suffix?status[]=confirmed", 404, 'event_not_found');
            }
        }
        $this->login('second');
        foreach (['', '/export'] as $suffix) {
            $this->assertError("/api/v1/organizer/events/{$this->event}/participants$suffix?status[]=confirmed", 403, 'forbidden');
        }
    }

    #[TestDox('Принятый импорт передаёт и снимает доступ к списку и реальному CSV при прежних токенах; старая версия его не возвращает')]
    public function testImportedAssignmentsAffectTheNextRequestWithTheSameTokens(): void
    {
        foreach ([['first', true], ['second', false]] as [$actor, $allowed]) {
            $this->login($actor);
            $this->assertEventAccess($allowed);
        }
        $this->import(2, $this->actors['second']['source']);
        foreach ([['first', false], ['second', true]] as [$actor, $allowed]) {
            $this->login($actor);
            $this->assertEventAccess($allowed);
        }
        $this->import(1, $this->actors['first']['source'], stale: true);
        $this->login('first');
        $this->assertEventAccess(false);
        $this->login('second');
        $this->assertEventAccess(true);
        $this->import(3, null);
        foreach (['first', 'second'] as $actor) {
            $this->login($actor);
            $this->assertEventAccess(false);
        }
        $this->login('admin');
        $this->assertCsv("/api/v1/admin/events/{$this->event}/participants/export");
    }

    #[TestDox('Изменение доверенной связи применяется следующим запросом без повторного входа')]
    public function testMappingChangesAffectTheSameSession(): void
    {
        $this->login('first');
        $this->assertEventAccess(true);
        $this->db->update('identity_user', ['organizer_source_id' => null], ['id' => $this->actors['first']['id']]);
        $this->assertEventAccess(false);
        $this->db->update('identity_user', ['organizer_source_id' => $this->actors['first']['source']], ['id' => $this->actors['second']['id']]);
        $this->login('second');
        $this->assertEventAccess(true);
    }

    #[TestDox('Отзыв роли организатора или администратора закрывает следующие запросы с прежним токеном')]
    public function testRoleRevocationAffectsTheSameSession(): void
    {
        foreach (['first' => 'organizer', 'admin' => 'admin'] as $actor => $scope) {
            $this->login($actor);
            $this->assertCsv("/api/v1/$scope/events/{$this->event}/participants/export");
            $this->client->request('GET', "/api/v1/$scope/events/{$this->event}/participants");
            self::assertResponseIsSuccessful();
            $this->db->update('identity_user', ['roles' => '[]'], ['id' => $this->actors[$actor]['id']]);
            foreach ($this->routes() as $path) {
                $this->assertError($path, 403, 'forbidden');
            }
        }
    }

    private function login(string $actor): void
    {
        $this->client->setServerParameter('HTTP_AUTHORIZATION', 'Bearer '.$this->actors[$actor]['token']);
    }

    private function routes(): array
    {
        $paths = ["/api/v1/admin/registrations/{$this->seat}/history"];
        foreach (['organizer', 'admin'] as $scope) {
            $paths[] = "/api/v1/$scope/events";
            $paths[] = "/api/v1/$scope/events/{$this->event}/participants";
            $paths[] = "/api/v1/$scope/events/{$this->event}/participants/export";
        }
        return $paths;
    }

    private function assertEventAccess(bool $allowed): void
    {
        $this->client->request('GET', '/api/v1/organizer/events?page_size=2147483647');
        self::assertResponseIsSuccessful();
        $events = json_decode($this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame($allowed, in_array($this->event, array_column($events['items'], 'eventId'), true));
        $path = "/api/v1/organizer/events/{$this->event}/participants";
        if (!$allowed) {
            $this->assertError($path, 403, 'forbidden');
            $this->assertError($path.'/export', 403, 'forbidden');
            return;
        }
        $this->client->request('GET', $path);
        self::assertResponseIsSuccessful();
        $body = json_decode($this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame([$this->email], array_column($body['items'], 'participantEmail'));
        $this->assertCsv($path.'/export');
    }

    private function assertCsv(string $path): void
    {
        $this->client->request('GET', $path);
        self::assertResponseStatusCodeSame(200);
        self::assertResponseHeaderSame('Content-Type', 'text/csv; charset=UTF-8');
        self::assertStringStartsWith('attachment;', $this->client->getResponse()->headers->get('Content-Disposition', ''));
        self::assertTrue($this->client->getResponse()->headers->hasCacheControlDirective('no-store'));
        $stream = fopen('php://temp', 'w+b');
        try {
            fwrite($stream, $this->client->getInternalResponse()->getContent());
            rewind($stream);
            self::assertSame(['e-mail', 'имя', 'дата записи', 'статус записи'], fgetcsv($stream, separator: ';', escape: ''));
            $row = fgetcsv($stream, separator: ';', escape: '');
            self::assertSame($this->email, $row[0]);
            self::assertSame('confirmed', $row[3]);
            self::assertFalse(fgetcsv($stream, separator: ';', escape: ''));
        } finally {
            fclose($stream);
        }
    }

    private function assertError(string $path, int $status, string $code): void
    {
        $audits = $this->db->fetchOne('SELECT count(*) FROM export_audit WHERE event_id = ?', [$this->event]);
        $this->client->request('GET', $path);
        $response = $this->client->getResponse();
        $this->assertJsonResponse($response, $status, 'ErrorResponse');
        self::assertTrue($response->headers->hasCacheControlDirective('no-store'));
        self::assertFalse($response->headers->has('Content-Disposition'));
        $body = $response->getContent();
        self::assertSame($code, json_decode($body, true, flags: JSON_THROW_ON_ERROR)['error']['code']);
        foreach ([$this->email, 'Участник', $this->seat, 'e-mail;имя'] as $private) {
            self::assertStringNotContainsString($private, $body);
        }
        self::assertSame($audits, $this->db->fetchOne('SELECT count(*) FROM export_audit WHERE event_id = ?', [$this->event]));
    }

    private function import(int $version, ?string $organizer, bool $stale = false): void
    {
        $snapshot = [
            'sourceId' => $this->event, 'sourceVersion' => $version, 'published' => true,
            'startsAt' => '2030-01-01T12:00:00+00:00', 'timezone' => 'Europe/Moscow', 'capacity' => 10,
            'organizerId' => $organizer, 'speakers' => [],
            'translations' => ['ru' => ['title' => 'Рабочее событие', 'description' => '']],
        ];
        $source = new BitrixEventSource(new MockHttpClient(new MockResponse(json_encode(['schemaVersion' => 2, 'items' => [$snapshot]], JSON_THROW_ON_ERROR))), 'https://bitrix.example.test/events', 'test-key');
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $result = (new SyncEvents($source, new ImportEvent($em), $em))->sync();
        self::assertSame(0, $result->invalid);
        self::assertSame($stale ? 0 : 1, $result->applied);
        self::assertSame($stale ? 1 : 0, $result->stale);
    }
}
