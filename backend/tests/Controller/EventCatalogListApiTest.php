<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Registration\CreateRegistration;
use App\Registration\SeatParticipant;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

#[TestDox('HTTP API каталога событий')]
final class EventCatalogListApiTest extends WebTestCase
{
    #[TestDox('OpenAPI объявляет операцию listEvents для каталога')]
    public function testDocumentationDeclaresListEvents(): void
    {
        $client = self::createClient();
        $client->request('GET', '/api/doc.json');
        self::assertResponseIsSuccessful();
        $document = json_decode($client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('listEvents', $document['paths']['/api/v1/{locale}/events']['get']['operationId'] ?? null);
    }

    #[TestDox('Страницы упорядочены по времени и идентификатору, снятые события исключены')]
    public function testStablePagination(): void
    {
        $fixtures = [
            ['catalog-tie-b', '2030-01-20', true],
            ['catalog-tie-a', '2030-01-20', true],
            ['catalog-withdrawn', '2029-01-01', false],
        ];
        for ($day = 1; $day <= 19; ++$day) {
            $fixtures[] = [sprintf('catalog-%02d', 20 - $day), sprintf('2030-01-%02d', $day), true];
        }

        $this->withCatalog($fixtures, function (KernelBrowser $client): void {
            $expected = array_map(static fn (int $id): string => sprintf('catalog-%02d', $id), range(19, 1));
            $this->assertPage($client, '', 1, 21, [...$expected, 'catalog-tie-a']);
            $this->assertPage($client, '?page=0002', 2, 21, ['catalog-tie-b']);
            $this->assertPage($client, '?page=2147483647', 2147483647, 21, []);
        });
    }

    #[TestDox('Пустой каталог возвращает пустую страницу и нулевое число событий')]
    public function testEmptyCatalog(): void
    {
        $this->withCatalog([], fn (KernelBrowser $client) => $this->assertPage($client, '', 1, 0, []));
    }

    #[TestDox('page_size задаёт размер страницы, а выход за последнюю страницу возвращает пустой список')]
    public function testClientPageSize(): void
    {
        $this->withCatalog([
            ['size-a', '2030-01-01', true],
            ['size-b', '2030-01-02', true],
            ['size-c', '2030-01-03', true],
            ['size-d', '2030-01-04', true],
            ['size-e', '2030-01-05', true],
        ], function (KernelBrowser $client): void {
            $this->assertPage($client, '?page_size=0002', 1, 5, ['size-a', 'size-b'], 2);
            $this->assertPage($client, '?page_size=2&page=2', 2, 5, ['size-c', 'size-d'], 2);
            $this->assertPage($client, '?page_size=2&page=3', 3, 5, ['size-e'], 2);
            $this->assertPage($client, '?page_size=2&page=4', 4, 5, [], 2);
            $this->assertPage($client, '?page_size=1', 1, 5, ['size-a'], 1);
            $this->assertPage($client, '?page_size=30', 1, 5, ['size-a', 'size-b', 'size-c', 'size-d', 'size-e'], 30);
            $this->assertPage($client, '?page_size=2147483647&page=2147483647', 2147483647, 5, [], 2147483647);
        });
    }

    #[TestDox('Каталог возвращает бесплатную и платную цену без потери точности')]
    public function testPrices(): void
    {
        $this->withCatalog([
            ['catalog-price-null', '2030-01-01', true],
            ['catalog-price-zero', '2030-01-02', true, 0, 'RUB'],
            ['catalog-price-paid', '2030-01-03', true, 12345, 'EUR'],
            ['catalog-price-max-safe', '2030-01-04', true, 9007199254740991, 'RUB'],
            ['catalog-price-unsafe', '2030-01-05', true, 9007199254740992, 'RUB'],
            ['catalog-price-max', '2030-01-06', true, PHP_INT_MAX, 'RUB'],
        ], static function (KernelBrowser $client): void {
            $client->request('GET', '/api/v1/ru/events');
            self::assertResponseStatusCodeSame(200);
            $body = json_decode($client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
            $prices = [];
            foreach ($body['items'] as $item) {
                self::assertArrayHasKey('amountMinor', $item);
                self::assertArrayHasKey('currency', $item);
                $prices[$item['sourceId']] = [$item['amountMinor'], $item['currency']];
            }
            self::assertSame([
                'catalog-price-null' => [0, null],
                'catalog-price-zero' => [0, null],
                'catalog-price-paid' => [12345, 'EUR'],
                'catalog-price-max-safe' => [9007199254740991, 'RUB'],
                'catalog-price-unsafe' => ['9007199254740992', 'RUB'],
                'catalog-price-max' => ['9223372036854775807', 'RUB'],
            ], $prices);
        });
    }

    #[TestDox('Каталог и детали сразу исключают истекший резерв из занятости')]
    public function testLiveAvailability(): void
    {
        $id = 'catalog-hold';
        $this->withCatalog([[$id, '2030-01-01', true, 100, 'RUB']], function (KernelBrowser $client) use ($id): void {
            $db = self::getContainer()->get(Connection::class);
            $email = 'catalog-hold@example.org';
            $user = $db->fetchOne("INSERT INTO identity_user (id, normalized_email, roles)
                VALUES (gen_random_uuid(), ?, '[\"ROLE_PARTICIPANT\"]') RETURNING id", [$email]);
            $group = self::getContainer()->get(CreateRegistration::class)->create(
                $user,
                $email,
                $id,
                [new SeatParticipant('Guest', $email)],
                null,
            );

            $this->assertAvailabilityInBothResponses($client, $id, 0, false, 'no_seats');
            $db->executeStatement("UPDATE registration SET hold_created_at = clock_timestamp() - interval '20 minutes',
                hold_expires_at = date_trunc('second', clock_timestamp()) WHERE group_id = ?", [$group->groupId]);
            $this->assertAvailabilityInBothResponses($client, $id, 1, true, null);
            self::assertSame('pending_payment', $db->fetchOne('SELECT status FROM registration WHERE group_id = ?', [$group->groupId]));
        });
    }

    private function assertAvailabilityInBothResponses(KernelBrowser $client, string $id, int $seats, bool $canRegister, ?string $reason): void
    {
        foreach (['/api/v1/ru/events', '/api/v1/ru/events/'.$id] as $path) {
            $client->request('GET', $path);
            self::assertResponseStatusCodeSame(200);
            $body = json_decode($client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
            $event = $body['event'] ?? $body['items'][0];
            self::assertSame($id, $event['sourceId']);
            self::assertArrayHasKey('availability', $event);
            $availability = $event['availability'];
            self::assertSame($seats, $availability['availableSeats']);
            self::assertSame($canRegister, $availability['canRegister']);
            self::assertSame($reason, $availability['reason']);
            self::assertIsString($availability['calculatedAt']);
        }
    }

    #[TestDox('GET и HEAD публичны и не кэшируются независимо от Bearer')]
    public function testPublicUncachedCatalog(): void
    {
        $this->withCatalog([['catalog-public', '2030-01-01', true]], function (KernelBrowser $client): void {
            $db = self::getContainer()->get(Connection::class);
            $user = $db->fetchOne("INSERT INTO identity_user (id, normalized_email, roles)
                VALUES (gen_random_uuid(), 'catalog-public@example.org', '[\"ROLE_PARTICIPANT\"]') RETURNING id");
            $token = 'catalog-valid-session';
            $db->executeStatement("INSERT INTO identity_session (id, user_id, token_hash, expires_at)
                VALUES (gen_random_uuid(), ?, ?, clock_timestamp() + interval '1 hour')", [$user, hash('sha256', $token)]);
            $client->request('GET', '/api/v1/auth/session', server: ['HTTP_AUTHORIZATION' => 'Bearer '.$token]);
            self::assertResponseStatusCodeSame(200);

            $guestBody = null;
            foreach (['', 'Bearer '.$token, 'Bearer invalid-catalog-session'] as $authorization) {
                foreach (['GET', 'HEAD'] as $method) {
                    $client->request($method, '/api/v1/ru/events', server: ['HTTP_AUTHORIZATION' => $authorization]);
                    self::assertResponseStatusCodeSame(200);
                    self::assertTrue($client->getResponse()->headers->hasCacheControlDirective('no-store'));
                    $body = $client->getResponse()->getContent();
                    if ('HEAD' === $method) {
                        self::assertSame('', $body);
                    } else {
                        $data = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
                        foreach ($data['items'] as &$item) {
                            unset($item['availability']['calculatedAt']);
                        }
                        unset($item);
                        $guestBody ??= $data;
                        self::assertSame($guestBody, $data);
                    }
                }
            }
            $client->request('GET', '/api/v1/ru/events?page=0', server: ['HTTP_AUTHORIZATION' => 'Bearer invalid-catalog-session']);
            self::assertResponseStatusCodeSame(422);
            self::assertTrue($client->getResponse()->headers->hasCacheControlDirective('no-store'));
        });
    }

    #[DataProvider('invalidPages')]
    #[TestDox('Некорректные параметры пагинации возвращают 422 в общем формате ошибки')]
    public function testInvalidPage(string $query): void
    {
        $client = self::createClient();
        $client->request('GET', '/api/v1/ru/events?'.$query);
        self::assertResponseStatusCodeSame(422);
        $body = json_decode($client->getResponse()->getContent(), false, 512, JSON_THROW_ON_ERROR);
        self::assertSame('invalid_event_query', $body->error->code);
        self::assertIsString($body->error->message);
        self::assertIsObject($body->error->details);
        self::assertIsString($body->error->requestId);
    }

    public static function invalidPages(): iterable
    {
        yield 'zero' => ['page=0'];
        yield 'past maximum' => ['page=2147483648'];
        yield 'overflow' => ['page=999999999999999999999999999999'];
        yield 'empty' => ['page='];
        yield 'negative' => ['page=-1'];
        yield 'plus sign' => ['page=%2B1'];
        yield 'space' => ['page=%201'];
        yield 'fraction' => ['page=1.0'];
        yield 'exponent' => ['page=1e0'];
        yield 'non-ASCII digit' => ['page=%D9%A1'];
        yield 'array' => ['page%5B%5D=1'];
        foreach (['0', '2147483648', '999999999999999999999999999999', '', '-1', '%2B1', '%201', '1.0', '1e0', '%D9%A1'] as $size) {
            yield 'page size '.$size => ['page_size='.$size];
        }
        yield 'page size array' => ['page_size%5B%5D=1'];
    }

    private function withCatalog(array $fixtures, callable $assertions): void
    {
        $client = self::createClient();
        $client->disableReboot();
        $db = self::getContainer()->get(Connection::class);
        $db->beginTransaction();
        try {
            $db->executeStatement('UPDATE event_content SET published = false WHERE published');
            foreach ($fixtures as $fixture) {
                [$id, $date, $published] = $fixture;
                $db->insert('event_content', [
                    'source_id' => $id,
                    'title' => 'Title',
                    'description' => 'Description',
                    'starts_at' => $date.'T12:00:00+00:00',
                    'timezone' => 'UTC',
                    'capacity' => 1,
                    'published' => $published,
                    'price_amount_minor' => $fixture[3] ?? null,
                    'price_currency' => $fixture[4] ?? null,
                ], ['published' => ParameterType::BOOLEAN]);
            }
            $assertions($client);
        } finally {
            $db->rollBack();
        }
    }

    private function assertPage(KernelBrowser $client, string $query, int $page, int $total, array $ids, int $pageSize = 20): void
    {
        $client->request('GET', '/api/v1/ru/events'.$query);
        self::assertResponseIsSuccessful();
        $body = json_decode($client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame(200, $client->getResponse()->getStatusCode());
        self::assertSame($page, $body['pagination']['page']);
        self::assertSame($pageSize, $body['pagination']['pageSize']);
        self::assertSame($total, $body['pagination']['totalItems']);
        self::assertTrue(array_is_list($body['items']));
        self::assertSame($ids, array_column($body['items'], 'sourceId'));
        foreach ($body['items'] as $item) {
            foreach (['title', 'description', 'startsAt', 'timezone'] as $field) {
                self::assertIsString($item[$field]);
            }
        }
    }
}
