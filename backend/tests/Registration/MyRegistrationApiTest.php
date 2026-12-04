<?php

declare(strict_types=1);

namespace App\Tests\Registration;

use App\Tests\Contract\ApiAssertions;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Yaml\Yaml;

#[TestDox('Детали места личного кабинета через реальный Symfony HTTP kernel')]
final class MyRegistrationApiTest extends WebTestCase
{
    use RegistrationFixtures;
    use ApiAssertions;

    private const string CONTRACT = __DIR__.'/../../openapi/eventhub.yaml';

    private KernelBrowser $client;
    private ?string $token = null;
    private string $currentUserId = '';
    private string $eventId;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->client->disableReboot();
        $this->db = self::getContainer()->get(Connection::class);
        $this->db->beginTransaction();
        $this->eventId = 'my-detail-'.bin2hex(random_bytes(5));
        $this->seedEvent($this->eventId);
    }

    protected function tearDown(): void
    {
        if ($this->db->isTransactionActive()) {
            $this->db->rollBack();
        }
        parent::tearDown();
    }

    #[TestDox('Участник открывает своё место, оформленное до появления аккаунта с participant_id=null')]
    public function testParticipantWithNullParticipantIdReadsOwnSeat(): void
    {
        $author = $this->seedUser('detail-author-'.bin2hex(random_bytes(5)).'@example.org');
        $colleagueEmail = 'Detail-Colleague-'.bin2hex(random_bytes(5)).'@example.org';
        $seat = $this->seedSeat($this->eventId, $colleagueEmail, $author);
        $this->setName($seat, 'Коллега');
        self::assertNull($this->db->fetchOne('SELECT participant_id FROM registration WHERE id = ?', [$seat]));

        $this->authenticate(mb_strtolower($colleagueEmail));
        $body = $this->show($seat);

        self::assertSame($seat, $body['registrationId']);
        self::assertSame($colleagueEmail, $body['participant']['email'], 'Право даёт подтверждённый email, а не participant_id.');
        self::assertSame('Коллега', $body['participant']['name']);
        self::assertSame('confirmed', $body['status']);
        self::assertNull($this->db->fetchOne('SELECT participant_id FROM registration WHERE id = ?', [$seat]), 'Чтение не привязывает место к аккаунту.');
    }

    #[TestDox('Автор группы открывает место созданной группы, даже не занимая своё')]
    public function testGroupAuthorReadsSeatOfOwnGroupWithoutOwnSeat(): void
    {
        $authorEmail = 'detail-group-author-'.bin2hex(random_bytes(5)).'@example.org';
        $author = $this->seedUser($authorEmail);
        $group = $this->seedGroup($this->eventId, $author);
        $colleagueSeat = $this->seedSeat($this->eventId, 'detail-group-colleague@example.org', $author, ['groupId' => $group]);

        $this->authenticate($authorEmail);
        $body = $this->show($colleagueSeat);

        self::assertSame($colleagueSeat, $body['registrationId']);
        self::assertSame($group, $body['groupId']);
        self::assertSame(0, (int) $this->db->fetchOne('SELECT count(*) FROM registration WHERE group_id = ? AND normalized_email = ?', [$group, $authorEmail]), 'У автора нет собственного места в группе.');
    }

    #[TestDox('Коллега получает только своё место без имён, email, ссылки оплаты и финансов остальных мест')]
    public function testColleagueReceivesOnlyOwnSeatWithoutForeignData(): void
    {
        $suffix = bin2hex(random_bytes(5));
        $authorEmail = 'detail-privacy-author-'.$suffix.'@example.org';
        $colleagueEmail = 'detail-privacy-colleague-'.$suffix.'@example.org';
        $strangerEmail = 'detail-privacy-stranger-'.$suffix.'@example.org';
        $author = $this->seedUser($authorEmail);
        $group = $this->seedGroup($this->eventId, $author);
        $authorSeat = $this->seedSeat($this->eventId, $authorEmail, $author, ['groupId' => $group]);
        $colleagueSeat = $this->seedSeat($this->eventId, $colleagueEmail, $author, ['groupId' => $group]);
        $strangerSeat = $this->seedSeat($this->eventId, $strangerEmail, $author, ['groupId' => $group]);
        $this->setName($authorSeat, 'Представитель');
        $this->setName($colleagueSeat, 'Коллега');
        $this->setName($strangerSeat, 'Сосед');
        $this->setPrice($authorSeat, 9900, 'RUB');
        $this->setPrice($strangerSeat, 4500, 'RUB');

        $this->authenticate($colleagueEmail);
        $registration = $this->show($colleagueSeat);
        $json = (string) $this->client->getResponse()->getContent();
        $body = $this->body();

        self::assertSame(['registration'], array_keys($body), 'Ответ деталей — именованная оболочка без состава группы.');
        self::assertSame(
            ['registrationId', 'groupId', 'eventId', 'isGroupAuthor', 'registrationMode', 'participant', 'event', 'status', 'createdAt', 'holdExpiresAt', 'amountMinor', 'currency', 'cancellation', 'financial', 'payment', 'refund', 'actions'],
            array_keys($body['registration']),
            'Ответ содержит только собственное место и его отмену.',
        );
        self::assertNull($registration['cancellation']);
        self::assertNull($registration['financial']);
        self::assertNull($registration['payment']);
        self::assertNull($registration['refund']);
        self::assertTrue($registration['actions']['cancel']['allowed']);
        self::assertSame('Коллега', $registration['participant']['name']);
        self::assertSame($colleagueEmail, $registration['participant']['email']);
        self::assertSame(0, $registration['amountMinor'], 'Возвращается цена собственного места.');
        self::assertNull($registration['currency']);
        foreach ([$authorEmail, $strangerEmail, 'Представитель', 'Сосед', 'seats', 'participants'] as $hidden) {
            self::assertStringNotContainsString($hidden, $json, 'Ответ не раскрывает данные других мест и группы.');
        }
    }

    #[TestDox('Административная и организаторская роли не расширяют личные права деталей')]
    public function testPrivilegedRolesDoNotWidenDetails(): void
    {
        $author = $this->seedUser('detail-role-author-'.bin2hex(random_bytes(5)).'@example.org');
        $foreignSeat = $this->seedSeat($this->eventId, 'detail-role-stranger@example.org', $author);

        $adminEmail = 'detail-role-admin-'.bin2hex(random_bytes(5)).'@example.org';
        $this->authenticate($adminEmail, ['ROLE_PARTICIPANT', 'ROLE_ADMIN']);
        $this->request($foreignSeat);
        $this->assertError(404, 'registration_not_found');
        self::assertNoStore();

        $organizerEmail = 'detail-role-organizer-'.bin2hex(random_bytes(5)).'@example.org';
        $this->authenticate($organizerEmail, ['ROLE_PARTICIPANT', 'ROLE_ORGANIZER']);
        $this->request($foreignSeat);
        $this->assertError(404, 'registration_not_found');

        $ownSeat = $this->seedSeat($this->eventId, $adminEmail, $this->currentUserId);
        self::assertSame($ownSeat, $this->show($ownSeat)['registrationId'], 'Собственное место администратора остаётся доступным по личному правилу.');
    }

    #[TestDox('Чужой, неизвестный и синтаксически неверный идентификаторы дают одинаковый 404 без кеширования')]
    public function testForeignUnknownAndMalformedIdsReturnTheSameNotFound(): void
    {
        $author = $this->seedUser('detail-404-author-'.bin2hex(random_bytes(5)).'@example.org');
        $foreignSeat = $this->seedSeat($this->eventId, 'detail-404-stranger@example.org', $author);
        $this->authenticate('detail-404-reader-'.bin2hex(random_bytes(5)).'@example.org');

        $identifiers = [
            'чужой' => $foreignSeat,
            'неизвестный' => '00000000-0000-4000-8000-000000000000',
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
            self::assertArrayNotHasKey('registration', $body, $label);
            $errors[$label] = $body['error'];
            self::assertSame('registration_not_found', $body['error']['code'], $label);
            self::assertSame([], $errors[$label]['details'], $label);
            unset($errors[$label]['requestId']);
        }

        self::assertCount(1, array_unique(array_map(
            static fn (array $error): string => json_encode($error, JSON_THROW_ON_ERROR),
            $errors,
        )), 'Недоступность и неверная форма идентификатора неразличимы.');
    }

    #[TestDox('Без действующей сессии отказ наступает раньше поиска места, а локаль пути проверяется до аутентификации')]
    public function testAuthenticationPrecedesQueryValidationAndLookup(): void
    {
        $this->guest();
        $this->rawRequest('/api/v1//me/registrations/not-a-uuid');
        self::assertSame(404, $this->client->getResponse()->getStatusCode(), 'Неподдерживаемая локаль пути не маршрутизируется до аутентификации.');

        $this->rawRequest('/api/v1/ru/me/registrations/not-a-uuid');
        $this->assertJsonResponse($this->client->getResponse(), 401, 'ErrorResponse');
        self::assertSame('unauthorized', $this->body()['error']['code']);
        self::assertSame('Bearer', $this->client->getResponse()->headers->get('WWW-Authenticate'));
        self::assertNoStore();

        $this->authenticate('detail-expired-'.bin2hex(random_bytes(5)).'@example.org');
        $this->db->executeStatement(
            "UPDATE identity_session SET expires_at = clock_timestamp() - interval '1 hour' WHERE token_hash = ?",
            [hash('sha256', (string) $this->token)],
        );
        $this->rawRequest('/api/v1/ru/me/registrations/not-a-uuid');
        $this->assertJsonResponse($this->client->getResponse(), 401, 'ErrorResponse');
        self::assertSame('unauthorized', $this->body()['error']['code']);
        self::assertNoStore();

        $this->guest();
        $this->request('00000000-0000-4000-8000-000000000000');
        $this->assertError(401, 'unauthorized');

        $this->authenticate('detail-invalid-path-'.bin2hex(random_bytes(5)).'@example.org');
        $this->rawRequest('/api/v1/de/me/registrations/00000000-0000-4000-8000-000000000000');
        self::assertSame(404, $this->client->getResponse()->getStatusCode(), 'Неподдерживаемая локаль пути не даёт ErrorResponse 422.');

        $this->request('00000000-0000-4000-8000-000000000000');
        $this->assertError(404, 'registration_not_found');
        self::assertNoStore();
    }

    #[TestDox('Некорректная локаль пути деталей места, как и прежний путь без неё, не маршрутизируется')]
    public function testMandatoryPathLocaleRejectsUnmatchedDetailRoutes(): void
    {
        $this->authenticate('detail-path-locale-'.bin2hex(random_bytes(5)).'@example.org');
        $seat = $this->seedSeat($this->eventId, 'detail-path-seat@example.org', $this->currentUserId);

        foreach ([
            'прежний путь без локали' => '/api/v1/me/registrations/'.$seat,
            'пустой сегмент локали' => '/api/v1//me/registrations/'.$seat,
            'неизвестная локаль' => '/api/v1/de/me/registrations/'.$seat,
            'числовая локаль' => '/api/v1/1/me/registrations/'.$seat,
        ] as $label => $path) {
            $this->rawRequest($path);
            self::assertSame(404, $this->client->getResponse()->getStatusCode(), $label);
        }

        self::assertSame($seat, $this->show($seat)['registrationId'], 'Действующая локаль пути оставляет место доступным.');
    }

    #[TestDox('Сохранённые цена и срок брони не заменяются обновлёнными данными события, а большая сумма приходит строкой')]
    public function testSavedMoneyAndHoldSurviveEventUpdate(): void
    {
        $email = 'detail-money-'.bin2hex(random_bytes(5)).'@example.org';
        $author = $this->authenticate($email);
        $holdExpiresAt = $this->absolute('+30 minutes');
        $seat = $this->seedSeat($this->eventId, $email, $author, [
            'status' => 'pending_payment',
            'holdCreatedAt' => $this->absolute('-5 minutes'),
            'holdExpiresAt' => $holdExpiresAt,
        ]);
        $this->setPrice($seat, 9900, 'RUB');
        $bigEvent = $this->seedTimedEvent(startsAt: '+2 days');
        $big = $this->seedSeat($bigEvent, $email, $author);
        $this->setPrice($big, 9007199254740992, 'RUB');

        $registration = $this->show($seat);
        self::assertSame(9900, $registration['amountMinor']);
        self::assertSame('RUB', $registration['currency']);
        self::assertSame('pending_payment', $registration['status'], 'Действующая бронь остаётся pending_payment.');
        self::assertSame($this->holdAsWire($seat), $registration['holdExpiresAt'], 'Срок брони возвращается как сохранённый момент.');
        self::assertSame('9007199254740992', $this->show($big)['amountMinor'], 'Большая сумма передаётся точной десятичной строкой.');

        // Перенос и новая цена мероприятия не меняют снимок уже созданного места.
        $newStartsAt = $this->absolute('+10 days');
        $newEndsAt = $this->absolute('+10 days 3 hours');
        $this->db->executeStatement(
            "UPDATE event_content SET starts_at = ?, ends_at = ?, price_amount_minor = 5000, price_currency = 'EUR' WHERE source_id = ?",
            [$newStartsAt, $newEndsAt, $this->eventId],
        );

        $updated = $this->show($seat);
        self::assertSame(9900, $updated['amountMinor'], 'Цена места — сохранённый снимок, а не текущая цена события.');
        self::assertSame('RUB', $updated['currency']);
        self::assertSame($registration['holdExpiresAt'], $updated['holdExpiresAt'], 'Первоначальный срок брони не пересчитывается.');
        self::assertSame($seat, $updated['registrationId']);
        self::assertSame($registration['groupId'], $updated['groupId']);
        $moscow = new \DateTimeZone('Europe/Moscow');
        self::assertSame(
            (new \DateTimeImmutable($newStartsAt))->setTimezone($moscow)->format(\DateTimeInterface::RFC3339),
            $updated['event']['startsAt'],
            'Дата и пояс берутся из актуальной проекции события.',
        );
        self::assertSame((new \DateTimeImmutable($newEndsAt))->setTimezone($moscow)->format(\DateTimeInterface::RFC3339), $updated['event']['endsAt']);
    }

    #[TestDox('Просроченный резерв отображается как expired по фактическому моменту чтения, а не по времени начала транзакции')]
    public function testStaleHoldUsesCurrentReadingInstantWithoutSideEffects(): void
    {
        $email = 'detail-hold-'.bin2hex(random_bytes(5)).'@example.org';
        $author = $this->authenticate($email);
        $stale = $this->seedSeat($this->eventId, $email, $author, [
            'status' => 'pending_payment',
            'holdCreatedAt' => $this->absolute('-2 hours'),
            'holdExpiresAt' => $this->absolute('-5 minutes'),
        ]);

        self::assertSame('expired', $this->show($stale)['status'], 'Истёкшая бронь не выглядит действующей без фонового обработчика.');
        self::assertSame('pending_payment', $this->db->fetchOne('SELECT status FROM registration WHERE id = ?', [$stale]), 'Чтение деталей не меняет сохранённое состояние.');

        // Транзакция проверки открыта в setUp: её начало — прежний момент, а бронь
        // истекает ровно в секунду фактического чтения, поэтому clock_timestamp()
        // обязан дать expired, а transaction_timestamp() оставил бы pending_payment.
        $instant = $this->nextReadingSecond();
        self::assertGreaterThan($this->dbSecond('transaction_timestamp()'), $instant, 'Момент чтения позже начала транзакции.');
        $boundaryEvent = $this->seedTimedEvent(startsAt: '+2 days');
        $boundary = $this->seedSeat($boundaryEvent, $email, $author, [
            'status' => 'pending_payment',
            'holdCreatedAt' => $this->absolute('-2 hours'),
            'holdExpiresAt' => $instant,
        ]);

        $this->awaitReadingSecond($instant);
        self::assertSame($instant, $this->dbSecond(), 'Запрос уложился в секунду момента чтения.');
        self::assertSame('expired', $this->show($boundary)['status'], 'Бронь, истекающая ровно в момент чтения, уже не действует.');
        self::assertSame('pending_payment', $this->db->fetchOne('SELECT status FROM registration WHERE id = ?', [$boundary]));
    }

    #[TestDox('Актуальное событие: публичный ID, локаль с русским fallback, пояс и снятие с публикации у прошедшего места')]
    public function testCurrentEventProjectionLocalizationAndUnpublishedHistoricalSeat(): void
    {
        $email = 'detail-event-'.bin2hex(random_bytes(5)).'@example.org';
        $author = $this->authenticate($email);
        $sourceId = $this->seedTimedEvent(
            startsAt: '-10 days',
            endsAt: '-9 days',
            timezone: 'Asia/Yekaterinburg',
            published: false,
            title: 'Русский митап',
        );
        $seat = $this->seedSeat($sourceId, $email, $author);

        $ru = $this->show($seat)['event'];
        self::assertSame('Русский митап', $ru['title']);
        self::assertSame($sourceId, $this->show($seat)['eventId'], 'Публичный идентификатор события совпадает с source_id.');
        self::assertSame('Asia/Yekaterinburg', $ru['timezone']);
        self::assertFalse($ru['published'], 'Снятое с публикации событие не скрывает доступное место.');
        self::assertStringEndsWith('+05:00', $ru['startsAt'], 'Момент передаётся в поясе мероприятия.');
        self::assertStringEndsWith('+05:00', (string) $ru['endsAt']);

        $fallback = $this->show($seat, locale: 'en')['event'];
        self::assertSame('Русский митап', $fallback['title'], 'Без перевода возвращается русское название.');
        self::assertSame($ru['startsAt'], $fallback['startsAt'], 'Локаль не меняет абсолютный момент.');

        $this->db->executeStatement("INSERT INTO event_translation (event_id, locale, title, description) VALUES (?, 'en', ?, '')", [$sourceId, 'English meetup']);
        self::assertSame('English meetup', $this->show($seat, locale: 'en')['event']['title']);
        self::assertSame('Русский митап', $this->show($seat)['event']['title'], 'Локаль по умолчанию — ru.');
        self::assertSame('Русский митап', $this->show($seat, ['locale' => 'en'])['event']['title'], 'Query locale не переопределяет язык пути.');
    }

    #[TestDox('Экспортированный контракт содержит маршрут, операцию, защиту, обязательную локаль пути и схему деталей места')]
    public function testExportedOperationAndResponseShape(): void
    {
        $document = Yaml::parseFile(self::CONTRACT);
        self::assertSame('3.2.0', $document['openapi']);
        $operation = $document['paths']['/api/v1/{locale}/me/registrations/{registrationId}']['get'] ?? null;
        self::assertIsArray($operation);
        self::assertSame('getMyRegistration', $operation['operationId']);
        self::assertSame([['bearerAuth' => []]], $operation['security'], 'Детали места требуют Bearer-сессию.');
        self::assertArrayNotHasKey('/api/v1/me/registrations/{registrationId}', $document['paths'], 'Прежний путь без локали не публикуется.');

        $parameters = [];
        foreach ($operation['parameters'] as $parameter) {
            $parameters[$parameter['name']] = $parameter;
        }
        self::assertSame(['locale', 'registrationId'], array_keys($parameters), 'Лишние параметры не публикуются.');
        self::assertSame('path', $parameters['locale']['in'], 'Локаль — параметр пути.');
        self::assertTrue($parameters['locale']['required']);
        self::assertSame(['ru', 'en'], $parameters['locale']['schema']['enum']);
        self::assertArrayNotHasKey('default', $parameters['locale']['schema'], 'У локали пути нет значения по умолчанию.');
        self::assertSame('path', $parameters['registrationId']['in']);
        self::assertTrue($parameters['registrationId']['required']);
        self::assertSame('string', $parameters['registrationId']['schema']['type']);

        self::assertSame('#/components/schemas/MyRegistrationResponse', $operation['responses']['200']['content']['application/json']['schema']['$ref']);
        foreach (['401', '404'] as $status) {
            self::assertSame('#/components/schemas/ErrorResponse', $operation['responses'][$status]['content']['application/json']['schema']['$ref']);
        }
        self::assertArrayNotHasKey('422', $operation['responses'], 'У деталей нет query-параметров и локальной ошибки 422.');
        $schemas = $document['components']['schemas'];
        self::assertSame(
            '#/components/schemas/MyRegistrationItem',
            $schemas['MyRegistrationResponse']['properties']['registration']['$ref'],
            'Оболочка деталей переиспользует модель места из списка.',
        );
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
        $this->currentUserId = $user;

        return $user;
    }

    private function guest(): void
    {
        $this->token = null;
    }

    /** @param array<string, mixed> $query */
    private function request(string $registrationId, array $query = [], string $locale = 'ru'): void
    {
        $this->rawRequest('/api/v1/'.$locale.'/me/registrations/'.rawurlencode($registrationId).([] === $query ? '' : '?'.http_build_query($query)));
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
    private function show(string $registrationId, array $query = [], string $locale = 'ru'): array
    {
        $this->request($registrationId, $query, $locale);
        $this->assertJsonResponse($this->client->getResponse(), 200, 'MyRegistrationResponse');
        self::assertNoStore();

        return $this->body()['registration'];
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

    /** Время БД с точностью до секунды — та же шкала, что у момента чтения. */
    private function dbSecond(string $expression = 'clock_timestamp()'): string
    {
        return (string) $this->db->fetchOne("SELECT to_char(date_trunc('second', $expression), 'YYYY-MM-DD HH24:MI:SS')");
    }

    /** Ближайшая целая секунда, в которую можно поместить момент чтения. */
    private function nextReadingSecond(): string
    {
        return (string) $this->db->fetchOne("SELECT to_char(date_trunc('second', clock_timestamp()) + interval '1 second', 'YYYY-MM-DD HH24:MI:SS')");
    }

    /**
     * Ждёт секунду чтения по часам БД. Интервал опроса только ограничивает
     * частоту запросов, а граница берётся из тех же часов, что и момент чтения.
     */
    private function awaitReadingSecond(string $second): void
    {
        $deadline = microtime(true) + 5.0;
        $reached = $this->dbSecond() >= $second;
        while (!$reached && microtime(true) < $deadline) {
            usleep(5000);
            $reached = $this->dbSecond() >= $second;
        }
        self::assertTrue($reached, 'Время БД не дошло до секунды чтения за отведённое время.');
    }

    private function seedTimedEvent(string $startsAt, ?string $endsAt = null, string $timezone = 'Europe/Moscow', bool $published = true, string $title = 'Митап'): string
    {
        $sourceId = 'my-detail-'.bin2hex(random_bytes(6));
        $this->seedEvent($sourceId, ['startsAt' => $this->absolute($startsAt), 'opensAt' => $this->absolute('-1 day'), 'timezone' => $timezone, 'published' => $published]);
        $this->db->executeStatement('UPDATE event_content SET title = ? WHERE source_id = ?', [$title, $sourceId]);
        $this->db->executeStatement('UPDATE event_translation SET title = ? WHERE event_id = ?', [$title, $sourceId]);
        if (null !== $endsAt) {
            $this->db->executeStatement('UPDATE event_content SET ends_at = ? WHERE source_id = ?', [$this->absolute($endsAt), $sourceId]);
        }

        return $sourceId;
    }

    /** Приводит относительное смещение фикстуры к абсолютному моменту для timestamptz. */
    private function absolute(string $moment): string
    {
        return str_starts_with($moment, '+') || str_starts_with($moment, '-')
            ? (new \DateTimeImmutable($moment))->format('Y-m-d H:i:sP')
            : $moment;
    }

    /** Момент в том же формате, в котором его передаёт DTO деталей. */
    private function holdAsWire(string $seatId): ?string
    {
        $hold = $this->db->fetchOne('SELECT hold_expires_at FROM registration WHERE id = ?', [$seatId]);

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
