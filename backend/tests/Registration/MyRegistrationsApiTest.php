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

#[TestDox('Список мест личного кабинета через реальный Symfony HTTP kernel')]
final class MyRegistrationsApiTest extends WebTestCase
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
        $this->eventId = 'my-list-'.bin2hex(random_bytes(5));
        $this->seedEvent($this->eventId);
    }

    protected function tearDown(): void
    {
        if ($this->db->isTransactionActive()) {
            $this->db->rollBack();
        }
        parent::tearDown();
    }

    #[TestDox('По умолчанию возвращаются текущие места, а past и all меняют только набор периода')]
    public function testDefaultPeriodAndPeriodSelection(): void
    {
        $email = 'period-'.bin2hex(random_bytes(5)).'@example.org';
        $this->authenticate($email);
        $past = $this->seedTimedEvent(startsAt: '-10 days', endsAt: '-9 days');
        $ongoing = $this->seedTimedEvent(startsAt: '-1 day', endsAt: '+1 day');
        $future = $this->seedTimedEvent(startsAt: '+2 days');
        $pastSeat = $this->seedSeat($past, $email, $this->currentUserId);
        $ongoingSeat = $this->seedSeat($ongoing, $email, $this->currentUserId);
        $futureSeat = $this->seedSeat($future, $email, $this->currentUserId);

        $body = $this->list();

        self::assertSame([$ongoingSeat, $futureSeat], $this->registrationIds($body), 'Текущие места упорядочены по началу события.');
        self::assertSame(['page' => 1, 'pageSize' => 20, 'totalItems' => 2], $body['pagination']);

        self::assertSame([$pastSeat], $this->registrationIds($this->list(['period' => 'past'])), 'Идущее событие с будущим окончанием остаётся текущим.');
        self::assertSame([$pastSeat, $ongoingSeat, $futureSeat], $this->registrationIds($this->list(['period' => 'all'])));
        self::assertSame(['page' => 1, 'pageSize' => 20, 'totalItems' => 3], $this->list(['period' => 'all'])['pagination']);
    }

    #[TestDox('Граница периода — окончание события, а при его отсутствии начало, включая точное совпадение с моментом чтения')]
    public function testPeriodBoundaryUsesEndsAtFallsBackToStartsAtAndIncludesEquality(): void
    {
        $email = 'boundary-'.bin2hex(random_bytes(5)).'@example.org';
        $this->authenticate($email);
        // Граница периода записывается на секунду, в которую попадёт момент чтения.
        $instant = $this->nextReadingSecond();
        $endedNow = $this->seedTimedEvent(startsAt: '-1 hour', endsAt: $instant);
        $startsNow = $this->seedTimedEvent(startsAt: $instant);
        $runningOver = $this->seedTimedEvent(startsAt: $instant, endsAt: '+1 hour');
        $endedSeat = $this->seedSeat($endedNow, $email, $this->currentUserId);
        $startingSeat = $this->seedSeat($startsNow, $email, $this->currentUserId);
        $runningSeat = $this->seedSeat($runningOver, $email, $this->currentUserId);

        $this->awaitReadingSecond($instant);
        $current = $this->registrationIds($this->list());
        $past = $this->list(['period' => 'past']);
        self::assertSame($instant, $this->dbSecond(), 'Оба запроса уложились в секунду момента чтения.');

        self::assertSame([$runningSeat], $current, 'Совпадение начала с моментом чтения не делает событие прошедшим, если окончание в будущем.');
        self::assertSame(
            [$startingSeat, $endedSeat],
            $this->registrationIds($past),
            'Окончание или начало ровно в момент чтения относится к прошедшим событиям.',
        );
        self::assertSame(['page' => 1, 'pageSize' => 20, 'totalItems' => 2], $past['pagination']);
    }

    #[TestDox('Чтение внутри открытой транзакции использует текущий момент, а не время её начала')]
    public function testReadingAfterTransactionStartUsesCurrentInstant(): void
    {
        $email = 'tx-instant-'.bin2hex(random_bytes(5)).'@example.org';
        $this->authenticate($email);
        // Транзакция проверки открыта в setUp: её начало — прежний момент чтения,
        // который не должен влиять ни на период, ни на действенность брони.
        $transactionStart = $this->dbSecond('transaction_timestamp()');
        $instant = $this->nextReadingSecond();
        self::assertGreaterThan($transactionStart, $instant, 'Момент чтения наступает позже начала транзакции.');

        $ended = $this->seedTimedEvent(startsAt: '-1 hour', endsAt: $instant);
        $endedSeat = $this->seedSeat($ended, $email, $this->currentUserId);
        $held = $this->seedTimedEvent(startsAt: '+1 day');
        $heldSeat = $this->seedSeat($held, $email, $this->currentUserId, [
            'status' => 'pending_payment',
            'holdCreatedAt' => $this->absolute('-2 hours'),
            'holdExpiresAt' => $instant,
        ]);

        $this->awaitReadingSecond($instant);
        $past = $this->list(['period' => 'past']);
        $current = $this->list();
        self::assertSame($instant, $this->dbSecond(), 'Оба запроса уложились в секунду момента чтения.');

        self::assertSame(
            [$endedSeat],
            $this->registrationIds($past),
            'Окончание ровно в текущий момент делает событие прошедшим, даже если транзакция началась раньше.',
        );
        self::assertSame([$heldSeat], $this->registrationIds($current), 'Прошедшее событие не остаётся в текущих.');
        self::assertSame(1, $past['pagination']['totalItems'], 'totalItems считается по тому же моменту чтения.');
        self::assertSame(1, $current['pagination']['totalItems']);
        self::assertSame(
            'expired',
            $this->itemsById($current)[$heldSeat]['status'],
            'Бронь, истекающая в текущий момент, не показывается действующей.',
        );
        self::assertSame(
            'pending_payment',
            $this->db->fetchOne('SELECT status FROM registration WHERE id = ?', [$heldSeat]),
            'Чтение не меняет сохранённое состояние места.',
        );
    }

    #[TestDox('Порядок устойчив при равных датах события и места')]
    public function testOrderIsStableForEqualEventAndSeatTimestamps(): void
    {
        $authorEmail = 'order-author-'.bin2hex(random_bytes(5)).'@example.org';
        $this->authenticate($authorEmail);
        $shared = $this->seedTimedEvent(startsAt: '+5 days');
        $group = $this->seedGroup($shared, $this->currentUserId);
        // Все места одной транзакции получают одинаковый created_at, поэтому
        // третьим критерием остаётся registrationId.
        $third = $this->seedSeat($shared, 'order1@example.org', $this->currentUserId, ['groupId' => $group]);
        $first = $this->seedSeat($shared, 'order2@example.org', $this->currentUserId, ['groupId' => $group]);
        $second = $this->seedSeat($shared, 'order3@example.org', $this->currentUserId, ['groupId' => $group]);
        $first = $this->fixId($first, '00000000-0000-4000-8000-000000000001');
        $second = $this->fixId($second, '00000000-0000-4000-8000-000000000002');
        $third = $this->fixId($third, '00000000-0000-4000-8000-000000000003');

        self::assertSame([$first, $second, $third], $this->registrationIds($this->list()), 'При равных датах места упорядочены по идентификатору.');

        $older = $this->seedTimedEvent(startsAt: '-20 days', endsAt: '-19 days');
        $newer = $this->seedTimedEvent(startsAt: '-10 days', endsAt: '-9 days');
        $olderSeat = $this->seedSeat($older, $authorEmail, $this->currentUserId);
        $newerSeat = $this->seedSeat($newer, $authorEmail, $this->currentUserId);

        self::assertSame(
            [$newerSeat, $olderSeat],
            $this->registrationIds($this->list(['period' => 'past'])),
            'Прошедшие места упорядочены по началу события по убыванию.',
        );
    }

    #[TestDox('totalItems считается после проверки прав и фильтра периода, а пустая и выходящая за список страницы сохраняют его')]
    public function testTotalItemsAndOutOfRangePages(): void
    {
        $email = 'pages-'.bin2hex(random_bytes(5)).'@example.org';
        $this->authenticate($email);
        $first = $this->seedSeat($this->seedTimedEvent(startsAt: '+1 day'), $email, $this->currentUserId);
        $second = $this->seedSeat($this->seedTimedEvent(startsAt: '+2 days'), $email, $this->currentUserId);
        $third = $this->seedSeat($this->seedTimedEvent(startsAt: '+3 days'), $email, $this->currentUserId);
        $foreignUser = $this->seedUser('pages-foreign-'.bin2hex(random_bytes(5)).'@example.org');
        $this->seedSeat($this->seedTimedEvent(startsAt: '+4 days'), 'pages-stranger@example.org', $foreignUser);

        $body = $this->list(['page' => '2', 'page_size' => '2']);

        self::assertSame([$third], $this->registrationIds($body));
        self::assertSame(['page' => 2, 'pageSize' => 2, 'totalItems' => 3], $body['pagination'], 'Чужое место не входит в общее число.');

        $beyond = $this->list(['page' => '9']);
        self::assertSame([], $beyond['items']);
        self::assertSame(['page' => 9, 'pageSize' => 20, 'totalItems' => 3], $beyond['pagination']);

        $extreme = $this->list(['page' => '2147483647', 'page_size' => '2147483647']);
        self::assertSame([], $extreme['items'], 'Максимальные page и page_size не переполняют смещение.');
        self::assertSame(['page' => 2147483647, 'pageSize' => 2147483647, 'totalItems' => 3], $extreme['pagination']);

        $this->authenticate('pages-empty-'.bin2hex(random_bytes(5)).'@example.org');
        $empty = $this->list();
        self::assertSame([], $empty['items']);
        self::assertSame(['page' => 1, 'pageSize' => 20, 'totalItems' => 0], $empty['pagination']);
    }

    #[TestDox('Без действующей сессии запрос отклоняется до проверки параметров и не кешируется')]
    public function testAuthenticationPrecedesQueryValidation(): void
    {
        $this->guest();
        $this->request(['page' => '0']);

        $this->assertJsonResponse($this->client->getResponse(), 401, 'ErrorResponse');
        self::assertSame('unauthorized', $this->body()['error']['code']);
        self::assertSame('Bearer', $this->client->getResponse()->headers->get('WWW-Authenticate'));
        self::assertNoStore();
        self::assertArrayNotHasKey('items', $this->body());

        $this->authenticate('expired-'.bin2hex(random_bytes(5)).'@example.org');
        $this->db->executeStatement(
            "UPDATE identity_session SET expires_at = clock_timestamp() - interval '1 hour' WHERE token_hash = ?",
            [hash('sha256', (string) $this->token)],
        );
        $this->request(['page' => '0']);
        $this->assertJsonResponse($this->client->getResponse(), 401, 'ErrorResponse');
        self::assertSame('unauthorized', $this->body()['error']['code']);
        self::assertNoStore();
        self::assertSame('Bearer', $this->client->getResponse()->headers->get('WWW-Authenticate'));

        $this->authenticate('guest-error-'.bin2hex(random_bytes(5)).'@example.org');
        $this->request(['page' => '0']);
        $this->assertError(422, 'invalid_registration_query');
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function invalidQueries(): iterable
    {
        yield 'page zero' => [['page' => '0']];
        yield 'page negative' => [['page' => '-1']];
        yield 'page fractional' => [['page' => '1.5']];
        yield 'page not a number' => [['page' => 'many']];
        yield 'page empty' => [['page' => '']];
        yield 'page padded' => [['page' => ' 1']];
        yield 'page out of range' => [['page' => '2147483648']];
        yield 'page array' => [['page' => ['1']]];
        yield 'page_size zero' => [['page_size' => '0']];
        yield 'page_size out of range' => [['page_size' => '2147483648']];
        yield 'page_size empty' => [['page_size' => '']];
        yield 'page_size array' => [['page_size' => ['10']]];
        yield 'period unknown' => [['period' => 'future']];
        yield 'period empty' => [['period' => '']];
        yield 'period array' => [['period' => ['current']]];
    }

    /**
     * @param array<string, mixed> $query
     */
    #[DataProvider('invalidQueries')]
    #[TestDox('Некорректный query списка возвращает 422 invalid_registration_query в общем формате')]
    public function testInvalidQueryHasCanonicalError(array $query): void
    {
        $this->authenticate('invalid-'.bin2hex(random_bytes(5)).'@example.org');

        $this->request($query);

        $this->assertError(422, 'invalid_registration_query');
        self::assertNoStore();
    }

    #[TestDox('Обязательная локаль пути: отсутствующая, пустая и неподдерживаемая локаль и прежний путь дают 404 до аутентификации')]
    public function testMandatoryPathLocaleRejectsUnmatchedRoutesBeforeAuthentication(): void
    {
        $email = 'path-locale-'.bin2hex(random_bytes(5)).'@example.org';
        $this->authenticate($email);

        $paths = [
            'прежний путь без локали' => '/api/v1/me/registrations',
            'пустой сегмент локали' => '/api/v1//me/registrations',
            'неподдерживаемая локаль' => '/api/v1/de/me/registrations',
        ];
        foreach ($paths as $label => $path) {
            $this->rawRequest($path);
            self::assertSame(404, $this->client->getResponse()->getStatusCode(), $label);
        }

        $this->guest();
        foreach ($paths as $label => $path) {
            $this->rawRequest($path);
            self::assertSame(404, $this->client->getResponse()->getStatusCode(), $label.' без сессии');
        }
    }

    #[TestDox('Query locale не входит в контракт и не переопределяет язык пути, даже будучи пустым, массивным или неизвестным')]
    public function testQueryLocaleDoesNotOverridePathLocale(): void
    {
        $email = 'query-locale-'.bin2hex(random_bytes(5)).'@example.org';
        $author = $this->authenticate($email);
        $sourceId = $this->seedTimedEvent(startsAt: '+3 days', title: 'Русский митап');
        $this->db->executeStatement("INSERT INTO event_translation (event_id, locale, title, description) VALUES (?, 'en', ?, '')", [$sourceId, 'English meetup']);
        $seat = $this->seedSeat($sourceId, $email, $author);

        foreach (['en' => 'en', 'неизвестная' => 'de', 'пустая' => '', 'массивная' => ['en']] as $label => $locale) {
            $items = $this->itemsById($this->list(['locale' => $locale]));
            self::assertSame('Русский митап', $items[$seat]['event']['title'], 'Query locale '.$label.' не меняет язык пути ru.');
        }
        self::assertSame('English meetup', $this->itemsById($this->list(locale: 'en'))[$seat]['event']['title'], 'Язык берётся из сегмента пути.');
        self::assertSame('Русский митап', $this->itemsById($this->list(locale: 'ru'))[$seat]['event']['title']);
    }

    #[TestDox('Коллега видит только своё место, автор — созданные места без дублей, роль не расширяет личный список')]
    public function testAccessScopeAndPrivacy(): void
    {
        $authorEmail = 'privacy-author-'.bin2hex(random_bytes(5)).'@example.org';
        $colleagueEmail = 'privacy-colleague-'.bin2hex(random_bytes(5)).'@example.org';
        $strangerEmail = 'privacy-stranger-'.bin2hex(random_bytes(5)).'@example.org';
        $author = $this->authenticate($authorEmail);
        $group = $this->seedGroup($this->eventId, $author);
        $authorSeat = $this->seedSeat($this->eventId, $authorEmail, $author, ['groupId' => $group]);
        $colleagueSeat = $this->seedSeat($this->eventId, $colleagueEmail, $author, ['groupId' => $group]);
        $foreignAuthor = $this->seedUser('privacy-foreign-'.bin2hex(random_bytes(5)).'@example.org');
        $strangerSeat = $this->seedSeat($this->eventId, $strangerEmail, $foreignAuthor);

        $authorBody = $this->list();
        self::assertEqualsCanonicalizing(
            [$authorSeat, $colleagueSeat],
            $this->registrationIds($authorBody),
            'Автор видит своё место и места созданной группы без дублей.',
        );
        self::assertCount(2, $authorBody['items']);
        self::assertSame(2, $authorBody['pagination']['totalItems']);
        $authorJson = (string) $this->client->getResponse()->getContent();
        self::assertStringNotContainsString($strangerEmail, $authorJson);

        $this->authenticate($colleagueEmail);
        $colleagueBody = $this->list();
        self::assertSame([$colleagueSeat], $this->registrationIds($colleagueBody), 'Коллега не получает места группы.');
        $colleagueJson = (string) $this->client->getResponse()->getContent();
        self::assertStringNotContainsString($authorEmail, $colleagueJson);
        self::assertStringNotContainsString($strangerEmail, $colleagueJson);
        self::assertSame(1, $colleagueBody['pagination']['totalItems']);

        $this->authenticate('privacy-admin-'.bin2hex(random_bytes(5)).'@example.org', ['ROLE_PARTICIPANT', 'ROLE_ADMIN']);
        $adminBody = $this->list();
        self::assertSame([], $adminBody['items'], 'Администратор без личного отношения не получает общий реестр.');
        self::assertSame(0, $adminBody['pagination']['totalItems']);

        $this->authenticate($strangerEmail);
        self::assertSame([$strangerSeat], $this->registrationIds($this->list()));
    }

    #[TestDox('Ответ содержит сохранённую цену и срок брони, а просроченный резерв не выглядит действующим')]
    public function testSavedMoneyAndEffectiveStatus(): void
    {
        $email = 'status-'.bin2hex(random_bytes(5)).'@example.org';
        $author = $this->authenticate($email);
        $free = $this->seedSeat($this->seedTimedEvent(startsAt: '+1 day'), $email, $author);
        $paid = $this->seedSeat($this->seedTimedEvent(startsAt: '+2 days'), $email, $author);
        $big = $this->seedSeat($this->seedTimedEvent(startsAt: '+3 days'), $email, $author);
        $stale = $this->seedSeat($this->seedTimedEvent(startsAt: '+4 days'), $email, $author, [
            'status' => 'pending_payment',
            'holdCreatedAt' => $this->absolute('-2 hours'),
            'holdExpiresAt' => $this->absolute('-5 minutes'),
        ]);
        $active = $this->seedSeat($this->seedTimedEvent(startsAt: '+5 days'), $email, $author, [
            'status' => 'pending_payment',
            'holdExpiresAt' => $this->absolute('+30 minutes'),
        ]);
        $cancelled = $this->seedSeat($this->seedTimedEvent(startsAt: '+6 days'), $email, $author, ['status' => 'cancelled']);
        $this->setPrice($paid, 9900, 'RUB');
        $this->setPrice($big, 9007199254740992, 'RUB');

        $items = $this->itemsById($this->list());

        self::assertSame(0, $items[$free]['amountMinor']);
        self::assertNull($items[$free]['currency'], 'Бесплатное место не возвращает валюту.');
        self::assertNull($items[$free]['holdExpiresAt']);
        self::assertSame(9900, $items[$paid]['amountMinor']);
        self::assertSame('RUB', $items[$paid]['currency']);
        self::assertSame('9007199254740992', $items[$big]['amountMinor'], 'Большая сумма передаётся точной десятичной строкой.');
        self::assertSame('expired', $items[$stale]['status'], 'Просроченная бронь не показывается действующей без фонового обработчика.');
        self::assertSame('pending_payment', $items[$active]['status']);
        self::assertSame('cancelled', $items[$cancelled]['status'], 'Отменённое место остаётся видимым.');
        self::assertSame('confirmed', $items[$paid]['status']);
        self::assertSame(
            'pending_payment',
            $this->db->fetchOne('SELECT status FROM registration WHERE id = ?', [$stale]),
            'Чтение не меняет сохранённое состояние места.',
        );
        // Метка брони передаётся как сохранённый момент, а не как признак активности.
        self::assertNotNull($items[$stale]['holdExpiresAt']);
    }

    #[TestDox('Название локализовано с русским fallback, а идентификатор, моменты и признак публикации не зависят от локали')]
    public function testCurrentEventProjectionAndLanguageFallback(): void
    {
        $email = 'event-'.bin2hex(random_bytes(5)).'@example.org';
        $author = $this->authenticate($email);
        $sourceId = $this->seedTimedEvent(startsAt: '+3 days', endsAt: '+3 days 2 hours', timezone: 'Asia/Yekaterinburg', published: false, title: 'Русский митап');
        $seat = $this->seedSeat($sourceId, $email, $author);

        $ru = $this->itemsById($this->list())[$seat];
        self::assertSame('Русский митап', $ru['event']['title']);
        self::assertSame($sourceId, $ru['eventId'], 'Публичный идентификатор события совпадает с source_id.');
        self::assertSame('Asia/Yekaterinburg', $ru['event']['timezone']);
        self::assertFalse($ru['event']['published'], 'Снятое с публикации событие не скрывает доступное место.');
        self::assertStringEndsWith('+05:00', $ru['event']['startsAt']);
        self::assertStringEndsWith('+05:00', $ru['event']['endsAt']);

        $enFallback = $this->itemsById($this->list(locale: 'en'))[$seat];
        self::assertSame('Русский митап', $enFallback['event']['title'], 'Без перевода возвращается русское название.');
        self::assertSame($ru['event']['startsAt'], $enFallback['event']['startsAt'], 'Локаль не меняет абсолютный момент.');

        $this->db->executeStatement("INSERT INTO event_translation (event_id, locale, title, description) VALUES (?, 'en', ?, '')", [$sourceId, 'English meetup']);
        self::assertSame('English meetup', $this->itemsById($this->list(locale: 'en'))[$seat]['event']['title']);
        self::assertSame('Русский митап', $this->itemsById($this->list())[$seat]['event']['title'], 'Локаль ru не зависит от наличия перевода.');
    }

    #[TestDox('Экспортированный контракт содержит операцию, обязательную локаль пути, параметры списка и общую схему ошибки')]
    public function testExportedOperationAndQueryShape(): void
    {
        $document = Yaml::parseFile(self::CONTRACT);
        self::assertSame('3.2.0', $document['openapi']);
        $operation = $document['paths']['/api/v1/{locale}/me/registrations']['get'] ?? null;
        self::assertIsArray($operation);
        self::assertSame('listMyRegistrations', $operation['operationId']);
        self::assertSame([['bearerAuth' => []]], $operation['security']);
        self::assertArrayNotHasKey('/api/v1/me/registrations', $document['paths'], 'Прежний путь без локали не публикуется.');

        $parameters = [];
        foreach ($operation['parameters'] as $parameter) {
            $parameters[$parameter['name']] = $parameter;
        }
        self::assertSame(['locale', 'page', 'page_size', 'period'], array_keys($parameters), 'Лишние параметры не публикуются.');
        self::assertSame('path', $parameters['locale']['in'], 'Локаль — параметр пути.');
        self::assertTrue($parameters['locale']['required'], 'Локаль пути обязательна.');
        self::assertSame('string', $parameters['locale']['schema']['type']);
        self::assertSame(['ru', 'en'], $parameters['locale']['schema']['enum']);
        self::assertArrayNotHasKey('default', $parameters['locale']['schema'], 'У локали пути нет значения по умолчанию.');
        foreach (['page', 'page_size', 'period'] as $name) {
            self::assertSame('query', $parameters[$name]['in']);
        }
        self::assertArrayNotHasKey('locale', array_filter($parameters, static fn (array $parameter): bool => 'query' === $parameter['in']), 'Query locale не входит в контракт.');
        self::assertSame(['type' => 'integer', 'default' => 1, 'maximum' => 2147483647, 'minimum' => 1], $parameters['page']['schema']);
        self::assertSame(['type' => 'integer', 'default' => 20, 'maximum' => 2147483647, 'minimum' => 1], $parameters['page_size']['schema']);
        self::assertSame(['current', 'past', 'all'], $parameters['period']['schema']['enum']);
        self::assertSame('current', $parameters['period']['schema']['default']);

        self::assertSame('#/components/schemas/MyRegistrationsResponse', $operation['responses']['200']['content']['application/json']['schema']['$ref']);
        foreach (['401', '422'] as $status) {
            self::assertSame('#/components/schemas/ErrorResponse', $operation['responses'][$status]['content']['application/json']['schema']['$ref']);
        }
        $schemas = $document['components']['schemas'];
        foreach (['MyRegistrationsResponse', 'MyRegistrationsPagination', 'MyRegistrationItem', 'MyRegistrationEvent', 'MyRegistrationParticipant'] as $schema) {
            self::assertArrayHasKey($schema, $schemas, 'Модель ответа публикуется под стабильным именем.');
        }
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
    private function request(array $query = [], string $locale = 'ru'): void
    {
        $this->rawRequest('/api/v1/'.$locale.'/me/registrations'.([] === $query ? '' : '?'.http_build_query($query)));
    }

    private function rawRequest(string $path): void
    {
        $this->client->request('GET', $path, server: ['HTTP_AUTHORIZATION' => null === $this->token ? '' : 'Bearer '.$this->token]);
    }

    /** @param array<string, mixed> $query @return array<string, mixed> */
    private function list(array $query = [], string $locale = 'ru'): array
    {
        $this->request($query, $locale);
        $this->assertJsonResponse($this->client->getResponse(), 200, 'MyRegistrationsResponse');
        self::assertNoStore();

        return $this->body();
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

    /** Время БД с точностью до секунды — та же шкала, что у момента чтения списка. */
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
        $sourceId = 'my-list-'.bin2hex(random_bytes(6));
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

    private function setPrice(string $seatId, int $amountMinor, ?string $currency): void
    {
        $this->db->executeStatement('UPDATE registration SET price_amount_minor = ?, price_currency = ? WHERE id = ?', [$amountMinor, $currency, $seatId]);
    }

    private function fixId(string $seatId, string $identifier): string
    {
        $this->db->executeStatement('UPDATE registration SET id = ? WHERE id = ?', [$identifier, $seatId]);

        return $identifier;
    }
}
