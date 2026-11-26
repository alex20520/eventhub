<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Registration\CreateRegistration;
use App\Registration\SeatParticipant;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

#[TestDox('Фильтр каталога по наличию свободных мест')]
final class EventCatalogAvailableOnlyApiTest extends WebTestCase
{
    #[TestDox('Свободные места учитываются до подсчёта и пагинации; истёкшие брони освобождают места')]
    public function testFreeSeatsAreFilteredBeforeCountingAndPagingRegardlessOfRegistrationState(): void
    {
        $client = self::createClient();
        $client->disableReboot();
        $db = self::getContainer()->get(Connection::class);
        $db->beginTransaction();
        try {
            $this->event($db, 'available-hold', '2090-01-01', price: 500);
            $this->event($db, 'available-conflict', '2090-01-02', syncStatus: 'sync_conflict');
            $this->event($db, 'available-closed', '2000-01-01');
            self::assertSame('registration_closed', self::page($client, ['available_only' => 'true', 'date_to' => '2000-01-01'])['items'][0]['availability']['reason']);

            $ids = [];
            foreach (range(3, 23) as $day) {
                $ids[] = $id = sprintf('available-%02d', $day);
                $this->event($db, $id, sprintf('2090-01-%02d', $day), opens: '2089-12-31T00:00:00Z');
            }
            $this->event($db, 'available-wrong-title', '2090-01-01', title: 'Different');
            $this->event($db, 'available-wrong-topic', '2090-01-01', topic: 'other');
            $this->event($db, 'available-wrong-city', '2090-01-01', city: 'other');
            $email = 'catalog-availability@example.org';
            $user = $db->fetchOne("INSERT INTO identity_user (id, normalized_email, roles)
                VALUES (gen_random_uuid(), ?, '[\"ROLE_PARTICIPANT\"]') RETURNING id", [$email]);
            $hold = self::getContainer()->get(CreateRegistration::class)->create($user, $email, 'available-hold', [new SeatParticipant('Guest', $email)], null);

            $filters = ['query' => 'catalogue', 'locale' => 'en', 'topic' => 'availability', 'date_from' => '2090-01-01', 'date_to' => '2090-01-31'];
            $without = self::page($client, $filters);
            self::assertSame(array_column($without['items'], 'sourceId'), array_column(self::page($client, $filters + ['available_only' => 'false'])['items'], 'sourceId'));
            self::assertSame(23, $without['pagination']['totalItems']);
            $first = self::page($client, $filters + ['available_only' => 'true']);
            self::assertSame(array_slice($ids, 0, 20), array_column($first['items'], 'sourceId'));
            self::assertSame(1, $first['pagination']['page']);
            self::assertSame(20, $first['pagination']['pageSize']);
            self::assertSame(21, $first['pagination']['totalItems']);
            self::assertSame(1, $first['items'][0]['availability']['availableSeats']);
            self::assertSame('registration_not_open', $first['items'][0]['availability']['reason']);
            $second = self::page($client, $filters + ['available_only' => 'true', 'page' => '2']);
            self::assertSame(array_slice($ids, 20), array_column($second['items'], 'sourceId'));
            self::assertSame(2, $second['pagination']['page']);
            self::assertSame(20, $second['pagination']['pageSize']);
            self::assertSame(21, $second['pagination']['totalItems']);

            $db->executeStatement("UPDATE registration SET hold_created_at = clock_timestamp() - interval '20 minutes',
                hold_expires_at = date_trunc('second', clock_timestamp()) WHERE group_id = ?", [$hold->groupId]);
            $released = self::page($client, $filters + ['available_only' => 'true']);
            self::assertSame(['available-hold', ...array_slice($ids, 0, 19)], array_column($released['items'], 'sourceId'));
            self::assertSame(22, $released['pagination']['totalItems']);
            self::assertSame(1, $released['items'][0]['availability']['availableSeats']);
            self::assertSame('pending_payment', $db->fetchOne('SELECT status FROM registration WHERE group_id = ?', [$hold->groupId]));
        } finally {
            $db->rollBack();
        }
    }

    #[DataProvider('invalidValues')]
    #[TestDox('Значения available_only, отличные от строк true и false, возвращают 422')]
    public function testRejectsOtherBooleanSpellings(string $query): void
    {
        $client = self::createClient();
        $client->request('GET', '/api/v1/events?'.$query);
        self::assertResponseStatusCodeSame(422);
        self::assertSame('invalid_event_query', json_decode($client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR)['error']['code']);
    }

    public static function invalidValues(): iterable
    {
        yield 'empty' => ['available_only='];
        yield 'numeric' => ['available_only=1'];
        yield 'capitalized' => ['available_only=True'];
        yield 'array' => ['available_only[]=true'];
    }

    private function event(Connection $db, string $id, string $day, string $title = 'Catalogue', string $city = 'available-test', string $topic = 'availability', ?string $opens = null, ?int $price = null, string $syncStatus = 'synced'): void
    {
        $db->insert('event_content', [
            'source_id' => $id, 'title' => $title, 'description' => '', 'starts_at' => $day.'T12:00:00Z',
            'timezone' => 'Europe/Moscow', 'capacity' => 1, 'published' => 'true', 'city_code' => $city,
            'topic_code' => $topic, 'registration_opens_at' => $opens, 'price_amount_minor' => $price,
            'price_currency' => null === $price ? null : 'RUB', 'sync_status' => $syncStatus,
        ]);
    }

    private static function page(KernelBrowser $client, array $filters): array
    {
        $client->request('GET', '/api/v1/events?'.http_build_query($filters + ['city' => 'available-test']));
        self::assertResponseStatusCodeSame(200);

        return json_decode($client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
    }
}
