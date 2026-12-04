<?php

declare(strict_types=1);

namespace App\Tests\Registration;

use App\Tests\Contract\ApiAssertions;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

#[TestDox('Единая заявка по groupId через HTTP')]
final class MyEventRegistrationApiTest extends WebTestCase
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
        $this->email = 'event-registration-'.bin2hex(random_bytes(6)).'@example.org';
        $this->author = $this->authenticate($this->email);
        $this->eventId = 'event-registration-'.bin2hex(random_bytes(6));
        $this->seedEvent($this->eventId, ['published' => false]);
        $this->db->executeStatement("INSERT INTO event_translation (event_id, locale, title, description) VALUES (?, 'en', 'Private event', '')", [$this->eventId]);
    }

    protected function tearDown(): void
    {
        if ($this->db->isTransactionActive()) {
            $this->db->rollBack();
        }
        parent::tearDown();
    }

    public static function locales(): iterable
    {
        yield 'ru' => ['ru'];
        yield 'en' => ['en'];
    }

    #[DataProvider('locales')]
    public function testSingleOwnSeatAndRefreshKeepCanonicalGroupId(string $locale): void
    {
        $group = $this->seedGroup($this->eventId, $this->author, 'self');
        $seat = $this->seedSeat($this->eventId, $this->email, $this->author, ['groupId' => $group]);
        $this->request($group, $locale);
        $this->assertJsonResponse($this->client->getResponse(), 200, 'MyRegistrationResponse');
        $first = $this->body();
        self::assertSame(['registration'], array_keys($first));
        self::assertSame($seat, $first['registration']['registrationId']);
        self::assertSame($group, $first['registration']['groupId']);
        self::assertTrue($first['registration']['isGroupAuthor']);
        self::assertFalse($first['registration']['event']['published']);
        self::assertSame('en' === $locale ? 'Private event' : 'Митап', $first['registration']['event']['title']);
        $this->request($group, $locale);
        self::assertSame($first, $this->body());
        self::assertSame(1, $this->countSeats($this->eventId));
    }

    #[DataProvider('locales')]
    public function testRepresentativeWithoutOwnSeatGetsGroupEvenWithOneColleague(string $locale): void
    {
        $group = $this->seedGroup($this->eventId, $this->author);
        $seat = $this->seedSeat($this->eventId, 'colleague-'.$this->email, $this->author, ['groupId' => $group]);
        $this->request($group, $locale);
        $this->assertJsonResponse($this->client->getResponse(), 200, 'MyRegistrationGroupResponse');
        self::assertSame(['group'], array_keys($this->body()));
        self::assertSame([$seat], array_column($this->body()['group']['seats'], 'registrationId'));
        $own = $this->seedSeat($this->eventId, $this->email, $this->author, ['groupId' => $group]);
        $this->request($group, $locale);
        $this->assertJsonResponse($this->client->getResponse(), 200, 'MyRegistrationGroupResponse');
        self::assertEqualsCanonicalizing([$seat, $own], array_column($this->body()['group']['seats'], 'registrationId'));
    }

    #[DataProvider('locales')]
    public function testColleagueGetsOnlyOwnCancelledSeatWithoutForeignData(string $locale): void
    {
        $group = $this->seedGroup($this->eventId, $this->author);
        $authorSeat = $this->seedSeat($this->eventId, $this->email, $this->author, ['groupId' => $group]);
        $colleagueEmail = 'colleague-'.$this->email;
        $own = $this->seedSeat($this->eventId, $colleagueEmail, $this->author, ['groupId' => $group, 'status' => 'cancelled']);
        $foreign = $this->seedSeat($this->eventId, 'foreign-'.$this->email, $this->author, ['groupId' => $group]);
        $this->db->executeStatement('UPDATE registration SET participant_name_snapshot = ?, price_amount_minor = ?, price_currency = ? WHERE id = ?', ['Секретное имя', 987654321, 'USD', $foreign]);
        $this->authenticate($colleagueEmail);
        self::assertNull($this->db->fetchOne('SELECT participant_id FROM registration WHERE id = ?', [$own]));
        $this->request($group, $locale);
        $this->assertJsonResponse($this->client->getResponse(), 200, 'MyRegistrationResponse');
        $body = $this->body();
        self::assertSame(['registration'], array_keys($body));
        self::assertSame($own, $body['registration']['registrationId']);
        self::assertSame('cancelled', $body['registration']['status']);
        self::assertFalse($body['registration']['isGroupAuthor']);
        self::assertNull($body['registration']['actions']['pay']);
        self::assertNull($body['registration']['payment']);
        self::assertNull($body['registration']['refund']);
        foreach ([$authorSeat, $foreign, 'foreign-'.$this->email, 'Секретное имя', '987654321', '"seats"', 'paymentUrl'] as $hidden) {
            self::assertStringNotContainsString($hidden, (string) $this->client->getResponse()->getContent());
        }
    }

    #[DataProvider('locales')]
    public function testForeignUnknownSeatIdAndMalformedIdAreIndistinguishable(string $locale): void
    {
        $group = $this->seedGroup($this->eventId, $this->author);
        $seat = $this->seedSeat($this->eventId, $this->email, $this->author, ['groupId' => $group]);
        $outsider = $this->authenticate('outsider-'.$this->email);
        $this->db->executeStatement('UPDATE identity_user SET roles = ? WHERE id = ?', ['["ROLE_PARTICIPANT","ROLE_ADMIN","ROLE_ORGANIZER"]', $outsider]);
        $expected = null;
        foreach ([$group, $seat, '00000000-0000-4000-8000-000000000000', 'not-a-uuid'] as $id) {
            $this->request($id, $locale);
            $this->assertJsonResponse($this->client->getResponse(), 404, 'ErrorResponse');
            self::assertSame('registration_group_not_found', $this->body()['error']['code']);
            $body = $this->body();
            self::assertIsString($body['error']['requestId']);
            unset($body['error']['requestId']);
            $expected ??= $body;
            self::assertSame($expected, $body);
            self::assertStringNotContainsString($this->email, (string) $this->client->getResponse()->getContent());
        }
        $this->token = '';
        $this->request('not-a-uuid', $locale);
        $this->assertJsonResponse($this->client->getResponse(), 401, 'ErrorResponse');
    }

    private function authenticate(string $email): string
    {
        $user = $this->seedUser($email);
        $this->token = bin2hex(random_bytes(24));
        $this->db->executeStatement("INSERT INTO identity_session (id, user_id, token_hash, expires_at) VALUES (gen_random_uuid(), ?, ?, clock_timestamp() + interval '1 hour')", [$user, hash('sha256', $this->token)]);
        return $user;
    }

    private function request(string $groupId, string $locale): void
    {
        $this->client->request('GET', '/api/v1/'.$locale.'/me/event-registrations/'.$groupId, server: ['HTTP_AUTHORIZATION' => 'Bearer '.$this->token]);
        self::assertStringContainsString('no-store', (string) $this->client->getResponse()->headers->get('Cache-Control'));
    }

    private function body(): array
    {
        return json_decode((string) $this->client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
    }
}
