<?php

declare(strict_types=1);

namespace App\Tests\Registration;

use App\Tests\Contract\ApiAssertions;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

#[TestDox('Серверные карточки кабинета')]
final class CabinetEventsApiTest extends WebTestCase
{
    use RegistrationFixtures;
    use ApiAssertions;

    private KernelBrowser $client;
    private string $token;
    private string $email;
    private string $author;
    private string $eventId;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->client->disableReboot();
        $this->db = self::getContainer()->get(Connection::class);
        $this->db->beginTransaction();
        $this->email = 'cabinet-'.bin2hex(random_bytes(6)).'@example.org';
        $this->author = $this->authenticate($this->email);
        $this->eventId = 'cabinet-'.bin2hex(random_bytes(6));
        $this->seedEvent($this->eventId, ['published' => false]);
    }

    protected function tearDown(): void
    {
        if ($this->db->isTransactionActive()) {
            $this->db->rollBack();
        }
        parent::tearDown();
    }

    #[TestDox('Пагинация и все счётчики считают карточки, полный состав смешанной группы не дробится')]
    public function testCardsAndCompleteGroupsAcrossPages(): void
    {
        $group = $this->seedGroup($this->eventId, $this->author);
        $own = $this->seat($this->email, '2026-01-01', ['groupId' => $group]);
        $active = $this->seat('active-'.$this->email, '2026-01-03', ['groupId' => $group]);
        $cancelled = $this->seat('cancelled-'.$this->email, '2026-01-04', ['groupId' => $group, 'status' => 'cancelled']);
        $expired = $this->seat('expired-'.$this->email, '2026-01-02', [
            'groupId' => $group, 'status' => 'pending_payment',
            'holdCreatedAt' => '2026-01-01', 'holdExpiresAt' => '2026-01-02',
        ]);
        $newest = $this->seat('new-'.$this->email, '2026-02-01');

        $first = $this->read(['page_size' => 1]);
        self::assertSame([$newest], array_column($first['items'], 'registrationId'));
        self::assertSame(['current' => 2, 'past' => 0, 'cancelled' => 1], $first['counts']);
        self::assertSame(['page' => 1, 'pageSize' => 1, 'totalItems' => 2], $first['pagination']);
        self::assertSame('group', $first['items'][0]['registrationMode']);
        self::assertSame([$newest], array_column($first['groups'][$first['items'][0]['groupId']], 'registrationId'));

        $second = $this->read(['page' => 2, 'page_size' => 1]);
        self::assertSame([$active], array_column($second['items'], 'registrationId'));
        self::assertEqualsCanonicalizing([$own, $active, $cancelled, $expired], array_column($second['groups'][$group], 'registrationId'));
        self::assertSame('expired', array_column($second['groups'][$group], 'status', 'registrationId')[$expired]);
        self::assertFalse($second['items'][0]['event']['published']);
        self::assertSame($first['counts'], $second['counts']);

        $cancelledPage = $this->read(['period' => 'cancelled', 'page_size' => 1]);
        self::assertSame([$cancelled], array_column($cancelledPage['items'], 'registrationId'));
        self::assertCount(4, $cancelledPage['groups'][$group]);
        self::assertSame(1, $cancelledPage['pagination']['totalItems']);

        $outside = $this->read(['page' => 2147483647, 'page_size' => 100]);
        self::assertSame([], $outside['items']);
        self::assertSame([], $outside['groups']);
        self::assertSame(2, $outside['pagination']['totalItems']);
        self::assertSame($first['counts'], $outside['counts']);
        self::assertSame(['email' => $this->email, 'name' => 'Участник'], $outside['profile']);
    }

    #[TestDox('Страница ограничивает число карточек, а группа больше размера страницы сохраняется целиком')]
    public function testLargeGroupIsNotSplitAndNewestCardsComeFirst(): void
    {
        $expected = [];
        for ($i = 1; $i <= 23; ++$i) {
            $expected[] = $this->seat('single-'.$i.'-'.$this->email, sprintf('2026-01-%02d', $i));
        }
        $group = $this->seedGroup($this->eventId, $this->author);
        $members = [];
        for ($i = 1; $i <= 25; ++$i) {
            $members[] = $this->seat('member-'.$i.'-'.$this->email, sprintf('2026-02-%02d', $i), ['groupId' => $group]);
        }
        $page = $this->read();
        self::assertCount(20, $page['items']);
        self::assertSame(24, $page['counts']['current']);
        self::assertSame(24, $page['pagination']['totalItems']);
        self::assertSame($members[24], $page['items'][0]['registrationId']);
        self::assertCount(25, $page['groups'][$group]);
        self::assertSame(array_merge([$members[24]], array_slice(array_reverse($expected), 0, 19)), array_column($page['items'], 'registrationId'));
        $second = $this->read(['page' => 2]);
        self::assertSame(array_slice(array_reverse($expected), 19), array_column($second['items'], 'registrationId'));
        self::assertCount(count($second['items']), $second['groups']);
    }

    #[TestDox('Коллега видит только своё место и свои счётчики, служебная роль не раскрывает группы')]
    public function testAccessScopeAndProfile(): void
    {
        $group = $this->seedGroup($this->eventId, $this->author);
        $this->seat($this->email, '2026-01-01', ['groupId' => $group]);
        $colleagueEmail = 'colleague-'.$this->email;
        $colleague = $this->seat($colleagueEmail, '2026-01-02', ['groupId' => $group]);
        $this->seat('other-'.$this->email, '2026-01-03', ['groupId' => $group, 'status' => 'cancelled']);
        $this->authenticate($colleagueEmail);
        $body = $this->read();
        self::assertSame([$colleague], array_column($body['items'], 'registrationId'));
        self::assertFalse($body['items'][0]['isGroupAuthor']);
        self::assertSame([], $body['groups']);
        self::assertSame(['current' => 1, 'past' => 0, 'cancelled' => 0], $body['counts']);
        self::assertStringNotContainsString('other-'.$this->email, (string) $this->client->getResponse()->getContent());

        $adminEmail = 'admin-'.$this->email;
        $admin = $this->authenticate($adminEmail);
        $this->db->executeStatement('UPDATE identity_user SET roles = ? WHERE id = ?', ['["ROLE_PARTICIPANT","ROLE_ADMIN"]', $admin]);
        $empty = $this->read();
        self::assertSame([], $empty['items']);
        self::assertSame([], $empty['groups']);
        self::assertSame(['current' => 0, 'past' => 0, 'cancelled' => 0], $empty['counts']);
        self::assertSame(['email' => $adminEmail, 'name' => null], $empty['profile']);
    }

    #[TestDox('Конец события определяет период, отменённые исключены из текущих и прошедших')]
    public function testPeriodBoundariesAndLatestOwnName(): void
    {
        $this->db->executeStatement("UPDATE event_content SET starts_at = clock_timestamp() - interval '1 day', ends_at = clock_timestamp() + interval '1 day' WHERE source_id = ?", [$this->eventId]);
        $ongoing = $this->seat($this->email, '2026-01-01');
        $pastId = $this->eventId.'-past';
        $this->seedEvent($pastId, ['startsAt' => '2026-01-01']);
        $past = $this->seedSeat($pastId, $this->email, $this->author);
        $cancelled = $this->seedSeat($pastId, 'cancelled-'.$this->email, $this->author, ['status' => 'cancelled']);
        $this->db->executeStatement('UPDATE registration SET participant_name_snapshot = ? WHERE id = ?', ['Последнее имя', $past]);
        $current = $this->read();
        self::assertSame([$ongoing], array_column($current['items'], 'registrationId'));
        self::assertSame(['current' => 1, 'past' => 1, 'cancelled' => 1], $current['counts']);
        self::assertSame('Последнее имя', $current['profile']['name']);
        self::assertSame([$past], array_column($this->read(['period' => 'past'])['items'], 'registrationId'));
        self::assertSame([$cancelled], array_column($this->read(['period' => 'cancelled'])['items'], 'registrationId'));

        $second = (string) $this->db->fetchOne("SELECT date_trunc('second', clock_timestamp()) - interval '1 second'");
        $this->db->executeStatement('UPDATE event_content SET ends_at = ? WHERE source_id = ?', [$second, $this->eventId]);
        self::assertSame(2, $this->read(['period' => 'past'])['counts']['past']);
    }

    #[DataProvider('invalidQueries')]
    public function testQueryValidation(array $query): void
    {
        $this->request($query);
        $this->assertJsonResponse($this->client->getResponse(), 422, 'ErrorResponse');
        self::assertSame('invalid_registration_query', $this->body()['error']['code']);
        self::assertStringContainsString('no-store', (string) $this->client->getResponse()->headers->get('Cache-Control'));
    }

    public static function invalidQueries(): iterable
    {
        foreach (['page' => ['0', '-1', '1e2', '2147483648', '', ['1']], 'page_size' => ['0', '101', '2147483647', '1.5', ['1']], 'period' => ['all', '', ['current']]] as $key => $values) {
            foreach ($values as $index => $value) {
                yield $key.'-'.$index => [[$key => $value]];
            }
        }
    }

    public function testGuestIsRejectedBeforeQueryValidation(): void
    {
        $this->token = '';
        $this->request(['page' => 0]);
        $this->assertJsonResponse($this->client->getResponse(), 401, 'ErrorResponse');
        self::assertStringContainsString('no-store', (string) $this->client->getResponse()->headers->get('Cache-Control'));
    }

    private function authenticate(string $email): string
    {
        $user = $this->seedUser($email);
        $this->token = bin2hex(random_bytes(24));
        $this->db->executeStatement("INSERT INTO identity_session (id, user_id, token_hash, expires_at) VALUES (gen_random_uuid(), ?, ?, clock_timestamp() + interval '1 hour')", [$user, hash('sha256', $this->token)]);

        return $user;
    }

    private function seat(string $email, string $createdAt, array $overrides = []): string
    {
        $seat = $this->seedSeat($this->eventId, $email, $this->author, $overrides);
        $this->db->executeStatement('UPDATE registration SET created_at = ? WHERE id = ?', [$createdAt, $seat]);

        return $seat;
    }

    private function request(array $query): void
    {
        $this->client->request('GET', '/api/v1/ru/me/cabinet-events?'.http_build_query($query), server: ['HTTP_AUTHORIZATION' => 'Bearer '.$this->token]);
    }

    private function read(array $query = []): array
    {
        $this->request($query);
        $this->assertJsonResponse($this->client->getResponse(), 200, 'CabinetEventsResponse');
        self::assertStringContainsString('no-store', (string) $this->client->getResponse()->headers->get('Cache-Control'));

        return $this->body();
    }

    private function body(): array
    {
        return json_decode((string) $this->client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
    }
}
