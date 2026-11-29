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

/**
 * Признак авторства группы в трёх персональных GET: список, детали места и
 * детали группы. Значение сравнивает текущего пользователя сессии с
 * `registration_group.created_by`; email места, participantId, роль и состояние
 * группы на него не влияют.
 */
#[TestDox('Авторство группы в персональных проекциях')]
final class GroupAuthorshipProjectionTest extends WebTestCase
{
    use RegistrationFixtures;
    use ApiAssertions;

    private const string CONTRACT = __DIR__.'/../../openapi/eventhub.yaml';

    private KernelBrowser $client;
    private ?string $token = null;
    private string $eventId;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->client->disableReboot();
        $this->db = self::getContainer()->get(Connection::class);
        $this->db->beginTransaction();
        $this->eventId = 'authorship-'.bin2hex(random_bytes(5));
        $this->seedEvent($this->eventId);
    }

    protected function tearDown(): void
    {
        if ($this->db->isTransactionActive()) {
            $this->db->rollBack();
        }
        parent::tearDown();
    }

    #[TestDox('Автор без собственного места получает isGroupAuthor=true в списке, месте и группе')]
    public function testAuthorWithoutOwnSeatIsAuthorEverywhere(): void
    {
        $suffix = bin2hex(random_bytes(5));
        $authorEmail = 'authorship-representative-'.$suffix.'@example.org';
        $author = $this->authenticate($authorEmail);
        $group = $this->seedGroup($this->eventId, $author);
        $colleagueSeat = $this->seedSeat($this->eventId, 'authorship-colleague-'.$suffix.'@example.org', $author, ['groupId' => $group]);

        $items = $this->list();
        self::assertSame([$colleagueSeat], $this->registrationIds($items));
        self::assertIsBool($items['items'][0]['isGroupAuthor'], 'Признак — JSON boolean, а не строка или число.');
        self::assertTrue($items['items'][0]['isGroupAuthor'], 'Представитель видит своё авторство в списке.');
        self::assertTrue($this->show($colleagueSeat)['isGroupAuthor'], 'Детали созданного места подтверждают авторство.');
        self::assertTrue($this->showGroup($group)['isGroupAuthor'], 'Детали группы подтверждают авторство.');
        self::assertSame(
            0,
            (int) $this->db->fetchOne('SELECT count(*) FROM registration WHERE group_id = ? AND normalized_email = ?', [$group, $authorEmail]),
            'У представителя нет собственного места, авторство не выводится из участия.',
        );
    }

    #[TestDox('Автор-участник получает true, а собственное место не дублируется')]
    public function testAuthorWhoIsParticipantSeesAuthorshipWithoutDuplicate(): void
    {
        $suffix = bin2hex(random_bytes(5));
        $authorEmail = 'authorship-member-'.$suffix.'@example.org';
        $author = $this->authenticate($authorEmail);
        $group = $this->seedGroup($this->eventId, $author);
        $ownSeat = $this->seedSeat($this->eventId, $authorEmail, $author, ['groupId' => $group]);
        $colleagueSeat = $this->seedSeat($this->eventId, 'authorship-member-colleague-'.$suffix.'@example.org', $author, ['groupId' => $group]);

        $items = $this->list(['period' => 'all']);
        self::assertCount(2, $items['items'], 'OR по email и авторству не дублирует собственное место автора.');
        self::assertCount(1, array_keys(array_column($items['items'], 'registrationId'), $ownSeat));
        $byId = $this->itemsById($items);
        self::assertTrue($byId[$ownSeat]['isGroupAuthor']);
        self::assertTrue($byId[$colleagueSeat]['isGroupAuthor']);
        self::assertTrue($this->show($ownSeat)['isGroupAuthor'], 'Автор-участник видит авторство в деталях своего места.');

        $groupSeats = $this->showGroup($group)['seats'];
        self::assertCount(2, $groupSeats);
        self::assertCount(1, array_keys(array_column($groupSeats, 'registrationId'), $ownSeat));
    }

    #[TestDox('Коллега с совпадающим email места не становится автором группы')]
    public function testColleagueIsNotGroupAuthorEvenWhenSeatEmailMatches(): void
    {
        $suffix = bin2hex(random_bytes(5));
        $author = $this->seedUser('authorship-owner-'.$suffix.'@example.org');
        $group = $this->seedGroup($this->eventId, $author);
        $colleagueEmail = 'authorship-guest-'.$suffix.'@example.org';
        $colleagueSeat = $this->seedSeat($this->eventId, $colleagueEmail, $author, ['groupId' => $group]);
        $this->seedSeat($this->eventId, 'authorship-neighbour-'.$suffix.'@example.org', $author, ['groupId' => $group]);

        $this->authenticate($colleagueEmail);
        $items = $this->list();
        self::assertSame([$colleagueSeat], $this->registrationIds($items), 'Доступное собственное место есть, авторства оно не даёт.');
        self::assertFalse($items['items'][0]['isGroupAuthor']);

        $registration = $this->show($colleagueSeat);
        self::assertFalse($registration['isGroupAuthor']);
        self::assertSame($colleagueEmail, $registration['participant']['email'], 'Признак не выводится из email места.');
        $this->requestGroup($group);
        $this->assertError(404, 'registration_group_not_found');
    }

    #[TestDox('Администратор без авторства получает false, полная чужая группа остаётся 404')]
    public function testAdministratorWithoutAuthorshipSeesFalseAndNoGroupComposition(): void
    {
        $suffix = bin2hex(random_bytes(5));
        $author = $this->seedUser('authorship-admin-owner-'.$suffix.'@example.org');
        $group = $this->seedGroup($this->eventId, $author);
        $adminEmail = 'authorship-admin-'.$suffix.'@example.org';
        $adminSeat = $this->seedSeat($this->eventId, $adminEmail, $author, ['groupId' => $group]);
        $this->seedSeat($this->eventId, 'authorship-admin-other-'.$suffix.'@example.org', $author, ['groupId' => $group]);

        $this->authenticate($adminEmail, ['ROLE_PARTICIPANT', 'ROLE_ADMIN']);
        $items = $this->list();
        self::assertSame([$adminSeat], $this->registrationIds($items), 'Администратор видит только собственное место.');
        self::assertFalse($items['items'][0]['isGroupAuthor'], 'Роль не делает администратора автором чужой группы.');
        self::assertFalse($this->show($adminSeat)['isGroupAuthor']);

        $this->requestGroup($group);
        $this->assertError(404, 'registration_group_not_found');
    }

    /**
     * @return iterable<string, array{array<string, mixed>, ?array{int, ?string}}>
     */
    public static function groupStates(): iterable
    {
        yield 'бесплатная' => [['status' => 'confirmed'], null];
        yield 'оплаченная' => [['status' => 'confirmed'], [9900, 'RUB']];
        yield 'истёкшая бронь' => [['status' => 'pending_payment', 'holdCreatedAt' => '-2 hours', 'holdExpiresAt' => '-1 hour'], [9900, 'RUB']];
        yield 'полностью отменённая' => [['status' => 'cancelled'], [9900, 'RUB']];
    }

    /**
     * @param array<string, mixed>      $seatOverrides
     * @param null|array{int, ?string} $price
     */
    #[DataProvider('groupStates')]
    #[TestDox('Авторство определяется created_by независимо от состояния группы')]
    public function testAuthorshipFollowsCreatedByRegardlessOfGroupState(array $seatOverrides, ?array $price): void
    {
        $suffix = bin2hex(random_bytes(5));
        $authorEmail = 'authorship-state-author-'.$suffix.'@example.org';
        $colleagueEmail = 'authorship-state-colleague-'.$suffix.'@example.org';
        $author = $this->seedUser($authorEmail);
        $group = $this->seedGroup($this->eventId, $author);
        if (isset($seatOverrides['holdCreatedAt'])) {
            $seatOverrides['holdCreatedAt'] = $this->absolute((string) $seatOverrides['holdCreatedAt']);
        }
        if (isset($seatOverrides['holdExpiresAt'])) {
            $seatOverrides['holdExpiresAt'] = $this->absolute((string) $seatOverrides['holdExpiresAt']);
        }
        $seat = $this->seedSeat($this->eventId, $colleagueEmail, $author, $seatOverrides + ['groupId' => $group]);
        if (null !== $price) {
            $this->setPrice($seat, $price[0], $price[1]);
        }

        $this->authenticate($colleagueEmail);
        $colleagueItems = $this->list(['period' => 'all']);
        self::assertSame([$seat], $this->registrationIds($colleagueItems));
        self::assertFalse($colleagueItems['items'][0]['isGroupAuthor'], 'Состояние группы не делает участника её автором.');
        $this->requestGroup($group);
        $this->assertError(404, 'registration_group_not_found');

        $this->authenticate($authorEmail);
        $authorItems = $this->list(['period' => 'all']);
        self::assertTrue($authorItems['items'][0]['isGroupAuthor'], 'Автор остаётся автором при любом состоянии группы.');
        self::assertTrue($this->show($seat)['isGroupAuthor']);
        self::assertTrue($this->showGroup($group)['isGroupAuthor']);
    }

    #[TestDox('Экспортированный контракт требует обязательный boolean isGroupAuthor в трёх персональных GET')]
    public function testContractRequiresBooleanAuthorshipInAllThreeResponses(): void
    {
        $document = Yaml::parseFile(self::CONTRACT);
        $schemas = $document['components']['schemas'];

        foreach (['MyRegistrationItem', 'MyRegistrationGroup'] as $schema) {
            self::assertContains('isGroupAuthor', $schemas[$schema]['required'], $schema.' требует признак авторства.');
            self::assertSame('boolean', $schemas[$schema]['properties']['isGroupAuthor']['type'], $schema.' публикует именно boolean.');
        }

        $list = $document['paths']['/api/v1/{locale}/me/registrations']['get'];
        self::assertSame('#/components/schemas/MyRegistrationsResponse', $list['responses']['200']['content']['application/json']['schema']['$ref']);
        self::assertSame(
            '#/components/schemas/MyRegistrationItem',
            $schemas['MyRegistrationsResponse']['properties']['items']['items']['$ref'],
            'Элемент списка использует общую схему места.',
        );
        $details = $document['paths']['/api/v1/{locale}/me/registrations/{registrationId}']['get'];
        self::assertSame('#/components/schemas/MyRegistrationResponse', $details['responses']['200']['content']['application/json']['schema']['$ref']);
        self::assertSame('#/components/schemas/MyRegistrationItem', $schemas['MyRegistrationResponse']['properties']['registration']['$ref']);
        $group = $document['paths']['/api/v1/{locale}/me/registration-groups/{groupId}']['get'];
        self::assertSame('#/components/schemas/MyRegistrationGroupResponse', $group['responses']['200']['content']['application/json']['schema']['$ref']);
        self::assertSame('#/components/schemas/MyRegistrationGroup', $schemas['MyRegistrationGroupResponse']['properties']['group']['$ref']);
    }

    /** @param list<string> $roles @return string идентификатор пользователя */
    private function authenticate(string $email, array $roles = ['ROLE_PARTICIPANT']): string
    {
        $user = $this->seedUser($email);
        if (['ROLE_PARTICIPANT'] !== $roles) {
            $this->db->executeStatement('UPDATE identity_user SET roles = ? WHERE id = ?', [json_encode($roles, JSON_THROW_ON_ERROR), $user]);
        }
        $this->token = bin2hex(random_bytes(24));
        $this->db->executeStatement(
            "INSERT INTO identity_session(id, user_id, token_hash, expires_at) VALUES (gen_random_uuid(), ?, ?, clock_timestamp() + interval '1 hour')",
            [$user, hash('sha256', $this->token)],
        );

        return $user;
    }

    /** @param array<string, mixed> $query @return array<string, mixed> */
    private function list(array $query = []): array
    {
        $this->rawRequest('/api/v1/ru/me/registrations'.([] === $query ? '' : '?'.http_build_query($query)));
        $this->assertJsonResponse($this->client->getResponse(), 200, 'MyRegistrationsResponse');
        $this->assertNoStore();

        return $this->body();
    }

    /** @return array<string, mixed> */
    private function show(string $registrationId): array
    {
        $this->rawRequest('/api/v1/ru/me/registrations/'.rawurlencode($registrationId));
        $this->assertJsonResponse($this->client->getResponse(), 200, 'MyRegistrationResponse');
        $this->assertNoStore();

        return $this->body()['registration'];
    }

    /** @return array<string, mixed> */
    private function showGroup(string $groupId): array
    {
        $this->requestGroup($groupId);
        $this->assertJsonResponse($this->client->getResponse(), 200, 'MyRegistrationGroupResponse');
        $this->assertNoStore();

        return $this->body()['group'];
    }

    private function requestGroup(string $groupId): void
    {
        $this->rawRequest('/api/v1/ru/me/registration-groups/'.rawurlencode($groupId));
    }

    private function rawRequest(string $path): void
    {
        $this->client->request('GET', $path, server: ['HTTP_AUTHORIZATION' => null === $this->token ? '' : 'Bearer '.$this->token]);
    }

    /** @return array<string, mixed> */
    private function body(): array
    {
        return json_decode((string) $this->client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
    }

    private function assertError(int $status, string $code): void
    {
        $this->assertJsonResponse($this->client->getResponse(), $status, 'ErrorResponse');
        self::assertSame($code, $this->body()['error']['code']);
        $this->assertNoStore();
    }

    private function assertNoStore(): void
    {
        self::assertStringContainsString('no-store', (string) $this->client->getResponse()->headers->get('Cache-Control'));
    }

    /** @param array<string, mixed> $body @return list<string> */
    private function registrationIds(array $body): array
    {
        return array_map(static fn (array $item): string => $item['registrationId'], $body['items']);
    }

    /** @param array<string, mixed> $body @return array<string, array<string, mixed>> */
    private function itemsById(array $body): array
    {
        $indexed = [];
        foreach ($body['items'] as $item) {
            $indexed[$item['registrationId']] = $item;
        }

        return $indexed;
    }

    private function setPrice(string $seatId, int $amountMinor, ?string $currency): void
    {
        $this->db->executeStatement('UPDATE registration SET price_amount_minor = ?, price_currency = ? WHERE id = ?', [$amountMinor, $currency, $seatId]);
    }

    /** Приводит относительное смещение фикстуры к абсолютному моменту для timestamptz. */
    private function absolute(string $moment): string
    {
        return str_starts_with($moment, '+') || str_starts_with($moment, '-')
            ? (new \DateTimeImmutable($moment))->format('Y-m-d H:i:sP')
            : $moment;
    }
}
