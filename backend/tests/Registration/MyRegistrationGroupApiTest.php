<?php

declare(strict_types=1);

namespace App\Tests\Registration;

use App\Tests\Contract\ApiAssertions;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Yaml\Yaml;

#[TestDox('Детали группы личного кабинета через реальный Symfony HTTP kernel')]
final class MyRegistrationGroupApiTest extends WebTestCase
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
        $this->eventId = 'my-group-'.bin2hex(random_bytes(5));
        $this->seedEvent($this->eventId);
    }

    protected function tearDown(): void
    {
        if ($this->db->isTransactionActive()) {
            $this->db->rollBack();
        }
        parent::tearDown();
    }

    #[TestDox('Автор читает полный состав группы, собственное место не дублируется')]
    public function testAuthorReadsFullCompositionWithOwnSeatOnce(): void
    {
        $suffix = bin2hex(random_bytes(5));
        $authorEmail = 'group-author-'.$suffix.'@example.org';
        $author = $this->authenticate($authorEmail);
        $group = $this->seedGroup($this->eventId, $author);
        $holdExpiresAt = $this->absolute('+30 minutes');
        $this->setGroupHold($group, $holdExpiresAt);
        $ownSeat = $this->seedSeat($this->eventId, $authorEmail, $author, ['groupId' => $group]);
        $firstSeat = $this->seedSeat($this->eventId, 'group-first-'.$suffix.'@example.org', $author, ['groupId' => $group]);
        $secondSeat = $this->seedSeat($this->eventId, 'group-second-'.$suffix.'@example.org', $author, ['groupId' => $group]);
        $this->setName($ownSeat, 'Представитель');
        $this->setName($firstSeat, 'Первый коллега');
        $this->setName($secondSeat, 'Второй коллега');
        $this->setPrice($ownSeat, 9900, 'RUB');
        $this->setPrice($firstSeat, 9900, 'RUB');
        $this->setPrice($secondSeat, 1500, 'RUB');

        $groupBody = $this->show($group);
        self::assertSame(['group'], array_keys($this->body()), 'Ответ — именованная оболочка группы.');
        self::assertSame($group, $groupBody['groupId']);
        self::assertSame($this->eventId, $groupBody['eventId'], 'Публичный идентификатор события совпадает с source_id.');
        self::assertSame(
            ['groupId', 'eventId', 'isGroupAuthor', 'registrationMode', 'event', 'seats', 'amountMinor', 'currency', 'holdExpiresAt'],
            array_keys($groupBody),
            'Кроме состава, сохранённых сумм и срока брони полей будущих задач нет.',
        );

        $seats = $groupBody['seats'];
        self::assertCount(3, $seats);
        $ids = array_column($seats, 'registrationId');
        sort($ids);
        $expected = [$ownSeat, $firstSeat, $secondSeat];
        sort($expected);
        self::assertSame($expected, $ids, 'Полный состав приходит ровно один раз на место.');
        self::assertSame(1, count(array_keys(array_column($seats, 'registrationId'), $ownSeat)), 'Собственное место автора не дублируется.');
        self::assertCount(3, array_unique(array_column(array_column($seats, 'participant'), 'email')), 'Места не дублируются по email.');
        self::assertSame(
            ['registrationId', 'participant', 'status', 'holdExpiresAt', 'amountMinor', 'currency', 'cancellation', 'financial', 'payment', 'refund', 'actions'],
            array_keys($seats[0]),
            'Место группы содержит только снимок своего места и сохранённую цену.',
        );
        $byId = array_column($seats, null, 'registrationId');
        self::assertSame('Представитель', $byId[$ownSeat]['participant']['name']);
        self::assertSame($authorEmail, $byId[$ownSeat]['participant']['email']);
        self::assertSame(9900, $byId[$ownSeat]['amountMinor']);
        self::assertSame(1500, $byId[$secondSeat]['amountMinor']);
        self::assertSame('RUB', $groupBody['currency']);
        self::assertSame(21300, $groupBody['amountMinor'], 'Сумма оставшихся мест по сохранённым ценам.');
        self::assertSame($this->groupHoldAsWire($group), $groupBody['holdExpiresAt'], 'Возвращается первоначальный срок брони группы.');
        self::assertSame('confirmed', $byId[$ownSeat]['status']);
        foreach ($seats as $seat) {
            self::assertNull($seat['payment']);
            self::assertNull($seat['refund']);
            self::assertTrue($seat['actions']['cancel']['allowed']);
        }
    }

    #[TestDox('Представитель без собственного места читает группу, бесплатная группа без срока брони')]
    public function testAuthorWithoutOwnSeatReadsGroup(): void
    {
        $suffix = bin2hex(random_bytes(5));
        $authorEmail = 'group-rep-'.$suffix.'@example.org';
        $author = $this->authenticate($authorEmail);
        $group = $this->seedGroup($this->eventId, $author);
        $colleague = $this->seedSeat($this->eventId, 'group-rep-colleague-'.$suffix.'@example.org', $author, ['groupId' => $group]);

        $groupBody = $this->show($group);
        self::assertCount(1, $groupBody['seats']);
        self::assertSame($colleague, $groupBody['seats'][0]['registrationId']);
        self::assertSame(0, $groupBody['amountMinor']);
        self::assertNull($groupBody['currency'], 'У бесплатной группы валюты нет.');
        self::assertNull($groupBody['holdExpiresAt'], 'У бесплатной группы срока брони нет.');
        self::assertSame(0, (int) $this->db->fetchOne('SELECT count(*) FROM registration WHERE group_id = ? AND normalized_email = ?', [$group, $authorEmail]), 'У автора нет собственного места.');
    }

    #[TestDox('Коллега не получает состав чужой для него группы и не различает его с чужим ID')]
    public function testColleagueCannotInferGroupComposition(): void
    {
        $suffix = bin2hex(random_bytes(5));
        $authorEmail = 'group-private-author-'.$suffix.'@example.org';
        $colleagueEmail = 'group-private-colleague-'.$suffix.'@example.org';
        $strangerEmail = 'group-private-stranger-'.$suffix.'@example.org';
        $author = $this->seedUser($authorEmail);
        $group = $this->seedGroup($this->eventId, $author);
        $colleagueSeat = $this->seedSeat($this->eventId, $colleagueEmail, $author, ['groupId' => $group]);
        $this->seedSeat($this->eventId, $strangerEmail, $author, ['groupId' => $group]);
        $this->setName($colleagueSeat, 'Коллега');

        $this->authenticate($colleagueEmail);
        $this->request($group);
        $this->assertError(404, 'registration_group_not_found');
        self::assertNoStore();
        $json = (string) $this->client->getResponse()->getContent();
        $body = $this->body();
        self::assertArrayNotHasKey('group', $body);
        self::assertArrayNotHasKey('seats', $body);
        foreach ([$authorEmail, $strangerEmail, 'Коллега'] as $hidden) {
            self::assertStringNotContainsString($hidden, $json, 'Ответ не раскрывает ни существование группы, ни её состав.');
        }

        // Отказ читает только группу: собственное место коллеги не меняется.
        self::assertSame('confirmed', $this->db->fetchOne('SELECT status FROM registration WHERE id = ?', [$colleagueSeat]));
    }

    #[TestDox('Роли администратора и организатора не расширяют /me до состава чужой группы')]
    public function testPrivilegedRolesDoNotWidenMe(): void
    {
        $author = $this->seedUser('group-role-author-'.bin2hex(random_bytes(5)).'@example.org');
        $group = $this->seedGroup($this->eventId, $author);

        $adminEmail = 'group-role-admin-'.bin2hex(random_bytes(5)).'@example.org';
        $this->authenticate($adminEmail, ['ROLE_PARTICIPANT', 'ROLE_ADMIN']);
        $this->request($group);
        $this->assertError(404, 'registration_group_not_found');

        // Участие в отдельном месте не даёт права на состав группы, даже для администратора.
        $this->seedSeat($this->eventId, $adminEmail, $author, ['groupId' => $group]);
        $this->request($group);
        $this->assertError(404, 'registration_group_not_found');
        self::assertNoStore();

        $organizerEmail = 'group-role-organizer-'.bin2hex(random_bytes(5)).'@example.org';
        $this->authenticate($organizerEmail, ['ROLE_PARTICIPANT', 'ROLE_ORGANIZER']);
        $this->request($group);
        $this->assertError(404, 'registration_group_not_found');

        // Автор с административной ролью читает собственную группу: роль не требуется и не мешает.
        $ownAdminEmail = 'group-role-own-admin-'.bin2hex(random_bytes(5)).'@example.org';
        $ownAdmin = $this->authenticate($ownAdminEmail, ['ROLE_PARTICIPANT', 'ROLE_ADMIN']);
        $ownGroup = $this->seedGroup($this->eventId, $ownAdmin);
        $this->seedSeat($this->eventId, $ownAdminEmail, $ownAdmin, ['groupId' => $ownGroup]);
        self::assertSame($ownGroup, $this->show($ownGroup)['groupId']);
    }

    #[TestDox('Чужая, неизвестная и синтаксически неверная группа дают одинаковый 404 без кеширования')]
    public function testForeignUnknownAndMalformedIdsReturnTheSameNotFound(): void
    {
        $author = $this->seedUser('group-404-author-'.bin2hex(random_bytes(5)).'@example.org');
        $foreignGroup = $this->seedGroup($this->eventId, $author);
        $this->authenticate('group-404-reader-'.bin2hex(random_bytes(5)).'@example.org');

        $identifiers = [
            'чужая' => $foreignGroup,
            'неизвестная' => '00000000-0000-4000-8000-000000000000',
            'не UUID' => 'not-a-uuid',
            'обрезанный UUID' => '123e4567-e89b-12d3-a456-42661417400',
            'UUID с лишним символом' => '123e4567-e89b-12d3-a456-426614174000x',
            'SQL-подобный' => '1 OR 1=1',
        ];

        $errors = [];
        foreach ($identifiers as $label => $identifier) {
            $this->request($identifier);
            $this->assertJsonResponse($this->client->getResponse(), 404, 'ErrorResponse');
            self::assertNoStore();
            $body = $this->body();
            self::assertArrayNotHasKey('group', $body, $label);
            self::assertSame('registration_group_not_found', $body['error']['code'], $label);
            self::assertSame([], $body['error']['details'], $label);
            unset($body['error']['requestId']);
            $errors[$label] = $body['error'];
        }

        self::assertCount(1, array_unique(array_map(
            static fn (array $error): string => json_encode($error, JSON_THROW_ON_ERROR),
            $errors,
        )), 'Недоступность и неверная форма идентификатора неразличимы.');
    }

    #[TestDox('Без действующей сессии отказ наступает раньше поиска группы, а локаль пути проверяется до аутентификации')]
    public function testAuthenticationPrecedesQueryValidationAndLookup(): void
    {
        $this->guest();
        $this->rawRequest('/api/v1//me/registration-groups/not-a-uuid');
        self::assertSame(404, $this->client->getResponse()->getStatusCode(), 'Неподдерживаемая локаль пути не маршрутизируется до аутентификации.');

        $this->rawRequest('/api/v1/ru/me/registration-groups/not-a-uuid');
        $this->assertJsonResponse($this->client->getResponse(), 401, 'ErrorResponse');
        self::assertSame('unauthorized', $this->body()['error']['code']);
        self::assertSame('Bearer', $this->client->getResponse()->headers->get('WWW-Authenticate'));
        self::assertNoStore();

        $this->authenticate('group-expired-'.bin2hex(random_bytes(5)).'@example.org');
        $this->db->executeStatement(
            "UPDATE identity_session SET expires_at = clock_timestamp() - interval '1 hour' WHERE token_hash = ?",
            [hash('sha256', (string) $this->token)],
        );
        $this->rawRequest('/api/v1/ru/me/registration-groups/00000000-0000-4000-8000-000000000000');
        $this->assertError(401, 'unauthorized');

        $this->guest();
        $this->request('00000000-0000-4000-8000-000000000000');
        $this->assertError(401, 'unauthorized');

        $this->authenticate('group-invalid-path-'.bin2hex(random_bytes(5)).'@example.org');
        $this->rawRequest('/api/v1/de/me/registration-groups/00000000-0000-4000-8000-000000000000');
        self::assertSame(404, $this->client->getResponse()->getStatusCode(), 'Неподдерживаемая локаль пути не даёт ErrorResponse 422.');

        $this->request('00000000-0000-4000-8000-000000000000');
        $this->assertError(404, 'registration_group_not_found');
        self::assertNoStore();
    }

    #[TestDox('Некорректная локаль пути группы, как и прежний путь без неё, не маршрутизируется')]
    public function testMandatoryPathLocaleRejectsUnmatchedGroupRoutes(): void
    {
        $author = $this->authenticate('group-path-locale-'.bin2hex(random_bytes(5)).'@example.org');
        $group = $this->seedGroup($this->eventId, $author);
        $this->seedSeat($this->eventId, 'group-path-locale-seat@example.org', $author, ['groupId' => $group]);

        foreach ([
            'прежний путь без локали' => '/api/v1/me/registration-groups/'.$group,
            'пустой сегмент локали' => '/api/v1//me/registration-groups/'.$group,
            'неизвестная локаль' => '/api/v1/de/me/registration-groups/'.$group,
            'числовая локаль' => '/api/v1/1/me/registration-groups/'.$group,
        ] as $label => $path) {
            $this->rawRequest($path);
            self::assertSame(404, $this->client->getResponse()->getStatusCode(), $label);
        }

        self::assertSame($group, $this->show($group)['groupId'], 'Действующая локаль пути оставляет группу доступной.');
    }

    #[TestDox('Сохранённые цены, срок брони и актуальное локализованное событие не заменяются данными события')]
    public function testSavedMoneyHoldAndLocalizedCurrentEventSurviveEventUpdate(): void
    {
        $suffix = bin2hex(random_bytes(5));
        $authorEmail = 'group-event-'.$suffix.'@example.org';
        $author = $this->authenticate($authorEmail);
        $group = $this->seedGroup($this->eventId, $author);
        $holdExpiresAt = $this->absolute('+30 minutes');
        $this->setGroupHold($group, $holdExpiresAt);
        $seat = $this->seedSeat($this->eventId, $authorEmail, $author, ['groupId' => $group]);
        $this->setPrice($seat, 9900, 'RUB');

        $before = $this->show($group);
        self::assertSame(9900, $before['amountMinor']);
        self::assertSame('Митап', $before['event']['title'], 'Локаль по умолчанию — ru.');
        self::assertSame($this->eventId, $before['eventId']);

        $newStartsAt = $this->absolute('+10 days');
        $newEndsAt = $this->absolute('+10 days 3 hours');
        $this->db->executeStatement(
            "UPDATE event_content SET starts_at = ?, ends_at = ?, timezone = 'Asia/Yekaterinburg', price_amount_minor = 5000, price_currency = 'EUR' WHERE source_id = ?",
            [$newStartsAt, $newEndsAt, $this->eventId],
        );
        $this->db->executeStatement("UPDATE event_content SET title = 'Русский митап' WHERE source_id = ?", [$this->eventId]);
        $this->db->executeStatement("UPDATE event_translation SET title = 'Русский митап' WHERE event_id = ? AND locale = 'ru'", [$this->eventId]);

        $updated = $this->show($group);
        self::assertSame(9900, $updated['amountMinor'], 'Сумма считается по сохранённым ценам мест, а не по текущей цене события.');
        self::assertSame('RUB', $updated['currency']);
        self::assertSame($before['holdExpiresAt'], $updated['holdExpiresAt'], 'Первоначальный срок брони группы не пересчитывается.');
        self::assertSame('Русский митап', $updated['event']['title']);
        self::assertSame('Asia/Yekaterinburg', $updated['event']['timezone']);
        self::assertStringEndsWith('+05:00', $updated['event']['startsAt'], 'Момент передаётся в поясе мероприятия.');
        self::assertStringEndsWith('+05:00', (string) $updated['event']['endsAt']);

        $fallback = $this->show($group, locale: 'en')['event'];
        self::assertSame('Русский митап', $fallback['title'], 'Без перевода возвращается русское название.');
        self::assertSame($updated['event']['startsAt'], $fallback['startsAt'], 'Локаль не меняет абсолютный момент.');

        $this->db->executeStatement("INSERT INTO event_translation (event_id, locale, title, description) VALUES (?, 'en', ?, '')", [$this->eventId, 'English meetup']);
        self::assertSame('English meetup', $this->show($group, locale: 'en')['event']['title']);
        self::assertSame('Русский митап', $this->show($group, ['locale' => 'en'])['event']['title'], 'Query locale не переопределяет язык пути.');

        $this->db->executeStatement('UPDATE event_content SET published = false WHERE source_id = ?', [$this->eventId]);
        self::assertFalse($this->show($group)['event']['published'], 'Снятие с публикации не скрывает доступную группу.');
    }

    #[TestDox('Отменённые и истёкшие места остаются в составе, но не входят в сумму оставшихся мест')]
    public function testCancelledAndExpiredSeatsStayInCompositionButNotInAmount(): void
    {
        $suffix = bin2hex(random_bytes(5));
        $authorEmail = 'group-remaining-'.$suffix.'@example.org';
        $author = $this->authenticate($authorEmail);
        $group = $this->seedGroup($this->eventId, $author);
        $this->setGroupHold($group, $this->absolute('+30 minutes'));
        $remaining = $this->seedSeat($this->eventId, 'group-remaining-a-'.$suffix.'@example.org', $author, ['groupId' => $group]);
        $cancelled = $this->seedSeat($this->eventId, 'group-remaining-b-'.$suffix.'@example.org', $author, ['groupId' => $group, 'status' => 'cancelled']);
        $stale = $this->seedSeat($this->eventId, 'group-remaining-c-'.$suffix.'@example.org', $author, [
            'groupId' => $group,
            'status' => 'pending_payment',
            'holdCreatedAt' => $this->absolute('-2 hours'),
            'holdExpiresAt' => $this->absolute('-5 minutes'),
        ]);
        $this->setPrice($remaining, 9900, 'RUB');
        $this->setPrice($cancelled, 5000, 'RUB');
        $this->setPrice($stale, 3000, 'RUB');

        $groupBody = $this->show($group);
        $byId = array_column($groupBody['seats'], null, 'registrationId');
        self::assertCount(3, $groupBody['seats'], 'Отменённое и истёкшее места остаются в полном составе.');
        self::assertSame('cancelled', $byId[$cancelled]['status']);
        self::assertSame('expired', $byId[$stale]['status'], 'Просроченный резерв не выглядит действующим без фонового обработчика.');
        self::assertSame(9900, $groupBody['amountMinor'], 'В сумму входит только оставшееся место по сохранённой цене.');
        self::assertSame('RUB', $groupBody['currency']);
        self::assertSame('pending_payment', $this->db->fetchOne('SELECT status FROM registration WHERE id = ?', [$stale]), 'Чтение не меняет сохранённое состояние.');
    }

    #[TestDox('Большие суммы мест и группы передаются точными десятичными строками без округления')]
    public function testLargeMoneyStaysExactNearIntegerBoundary(): void
    {
        $suffix = bin2hex(random_bytes(5));
        $authorEmail = 'group-money-'.$suffix.'@example.org';
        $author = $this->authenticate($authorEmail);
        $group = $this->seedGroup($this->eventId, $author);
        $this->setGroupHold($group, $this->absolute('+30 minutes'));
        $unit = intdiv(PHP_INT_MAX, 2);
        $first = $this->seedSeat($this->eventId, 'group-money-a-'.$suffix.'@example.org', $author, ['groupId' => $group]);
        $second = $this->seedSeat($this->eventId, 'group-money-b-'.$suffix.'@example.org', $author, ['groupId' => $group]);
        $cancelled = $this->seedSeat($this->eventId, 'group-money-c-'.$suffix.'@example.org', $author, ['groupId' => $group, 'status' => 'cancelled']);
        $this->setPrice($first, $unit, 'RUB');
        $this->setPrice($second, $unit, 'RUB');
        $this->setPrice($cancelled, 9007199254740992, 'RUB');

        $groupBody = $this->show($group);
        $byId = array_column($groupBody['seats'], null, 'registrationId');
        self::assertSame((string) $unit, $byId[$first]['amountMinor'], 'Цена места выше максимально безопасного целого приходит строкой.');
        self::assertSame('9007199254740992', $byId[$cancelled]['amountMinor']);
        self::assertSame((string) ($unit * 2), $groupBody['amountMinor'], 'Сумма не округляется и не переполняется.');
        self::assertSame('9223372036854775806', $groupBody['amountMinor'], 'Точная сумма у границы PHP_INT_MAX.');
    }

    #[TestDox('Экспортированный контракт содержит маршрут, операцию, защиту, обязательную локаль пути и схему группы')]
    public function testExportedOperationAndResponseShape(): void
    {
        $document = Yaml::parseFile(self::CONTRACT);
        self::assertSame('3.2.0', $document['openapi']);
        $operation = $document['paths']['/api/v1/{locale}/me/registration-groups/{groupId}']['get'] ?? null;
        self::assertIsArray($operation);
        self::assertSame('getMyRegistrationGroup', $operation['operationId']);
        self::assertSame([['bearerAuth' => []]], $operation['security'], 'Детали группы требуют Bearer-сессию.');
        self::assertArrayNotHasKey('/api/v1/me/registration-groups/{groupId}', $document['paths'], 'Прежний путь без локали не публикуется.');

        $parameters = [];
        foreach ($operation['parameters'] as $parameter) {
            $parameters[$parameter['name']] = $parameter;
        }
        self::assertSame(['locale', 'groupId'], array_keys($parameters), 'Лишние параметры не публикуются.');
        self::assertSame('path', $parameters['locale']['in'], 'Локаль — параметр пути.');
        self::assertTrue($parameters['locale']['required']);
        self::assertSame(['ru', 'en'], $parameters['locale']['schema']['enum']);
        self::assertArrayNotHasKey('default', $parameters['locale']['schema'], 'У локали пути нет значения по умолчанию.');
        self::assertSame('path', $parameters['groupId']['in']);
        self::assertTrue($parameters['groupId']['required']);
        self::assertSame('string', $parameters['groupId']['schema']['type']);

        self::assertSame('#/components/schemas/MyRegistrationGroupResponse', $operation['responses']['200']['content']['application/json']['schema']['$ref']);
        foreach (['401', '404'] as $status) {
            self::assertSame('#/components/schemas/ErrorResponse', $operation['responses'][$status]['content']['application/json']['schema']['$ref']);
        }
        self::assertArrayNotHasKey('422', $operation['responses'], 'У группы нет query-параметров и локальной ошибки 422.');
        $schemas = $document['components']['schemas'];
        self::assertSame('#/components/schemas/MyRegistrationGroup', $schemas['MyRegistrationGroupResponse']['properties']['group']['$ref']);
        $group = $schemas['MyRegistrationGroup'];
        self::assertSame('#/components/schemas/MyRegistrationGroupSeat', $group['properties']['seats']['items']['$ref']);
        self::assertSame('#/components/schemas/MyRegistrationEvent', $group['properties']['event']['$ref'], 'Схема события переиспользуется.');
        self::assertSame('#/components/schemas/MyRegistrationParticipant', $schemas['MyRegistrationGroupSeat']['properties']['participant']['$ref'], 'Схема участника переиспользуется.');
        self::assertCount(2, $group['properties']['amountMinor']['oneOf'], 'Сумма передаётся числом или точной строкой.');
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

    private function guest(): void
    {
        $this->token = null;
    }

    /** @param array<string, mixed> $query */
    private function request(string $groupId, array $query = [], string $locale = 'ru'): void
    {
        $this->rawRequest('/api/v1/'.$locale.'/me/registration-groups/'.rawurlencode($groupId).([] === $query ? '' : '?'.http_build_query($query)));
    }

    private function rawRequest(string $path): void
    {
        $this->client->request('GET', $path, server: ['HTTP_AUTHORIZATION' => null === $this->token ? '' : 'Bearer '.$this->token]);
    }

    /**
     * @param array<string, mixed> $query
     *
     * @return array<string, mixed>
     */
    private function show(string $groupId, array $query = [], string $locale = 'ru'): array
    {
        $this->request($groupId, $query, $locale);
        $this->assertJsonResponse($this->client->getResponse(), 200, 'MyRegistrationGroupResponse');
        self::assertNoStore();

        return $this->body()['group'];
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
    }

    private function assertNoStore(): void
    {
        self::assertStringContainsString('no-store', (string) $this->client->getResponse()->headers->get('Cache-Control'));
    }

    /** Приводит относительное смещение фикстуры к абсолютному моменту для timestamptz. */
    private function absolute(string $moment): string
    {
        return str_starts_with($moment, '+') || str_starts_with($moment, '-')
            ? (new \DateTimeImmutable($moment))->format('Y-m-d H:i:sP')
            : $moment;
    }

    private function setGroupHold(string $groupId, string $holdExpiresAt): void
    {
        $this->db->executeStatement('UPDATE registration_group SET hold_expires_at = ? WHERE id = ?', [$holdExpiresAt, $groupId]);
    }

    private function groupHoldAsWire(string $groupId): ?string
    {
        $hold = $this->db->fetchOne('SELECT hold_expires_at FROM registration_group WHERE id = ?', [$groupId]);

        return null === $hold ? null : (new \DateTimeImmutable((string) $hold))->format(\DateTimeInterface::RFC3339);
    }

    private function setName(string $seatId, string $name): void
    {
        $this->db->executeStatement('UPDATE registration SET participant_name_snapshot = ? WHERE id = ?', [$name, $seatId]);
    }

    private function setPrice(string $seatId, int $amountMinor, ?string $currency): void
    {
        $this->db->executeStatement('UPDATE registration SET price_amount_minor = ?, price_currency = ? WHERE id = ?', [$amountMinor, $currency, $seatId]);
    }
}
