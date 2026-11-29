<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

#[TestDox('Диапазон дат ограничивает локальный календарный день каждого события')]
final class EventCatalogDateFilterApiTest extends WebTestCase
{
    #[DataProvider('bounds')]
    #[TestDox('Границы диапазона включают события по календарной дате в их часовом поясе')]
    public function testLocalDates(string $query, array $ids): void
    {
        $client = self::createClient();
        $db = self::getContainer()->get(Connection::class);
        $db->beginTransaction();
        try {
            $db->executeStatement('UPDATE event_content SET published = false WHERE published');
            foreach ([
                ['date-first', '0001-01-01T12:00:00Z', 'UTC'],
                ['date-east', '2028-02-29T23:30:00Z', 'Europe/Moscow'],
                ['date-west', '2028-02-29T23:30:00Z', 'America/New_York'],
                ['date-last', '9999-12-31T12:00:00Z', 'UTC'],
            ] as $row) {
                $db->executeStatement("INSERT INTO event_content (source_id, starts_at, timezone, title,
                    description, capacity, published) VALUES (?, ?, ?, 'Event', '', 1, true)", $row);
            }
            $client->request('GET', '/api/v1/ru/events?'.$query);
            self::assertResponseStatusCodeSame(200);
            $body = json_decode($client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
            self::assertSame($ids, array_column($body['items'], 'sourceId'));
            self::assertSame(count($ids), $body['pagination']['totalItems']);
        } finally {
            $db->rollBack();
        }
    }

    public static function bounds(): iterable
    {
        yield 'leap day' => ['date_from=2028-02-29&date_to=2028-02-29', ['date-west']];
        yield 'same instant, next local day' => ['date_from=2028-03-01&date_to=2028-03-01', ['date-east']];
        yield 'only upper bound' => ['date_to=2028-02-29', ['date-first', 'date-west']];
        yield 'only lower bound' => ['date_from=2028-03-01', ['date-east', 'date-last']];
        yield 'full year range' => ['date_from=0001-01-01&date_to=9999-12-31', ['date-first', 'date-east', 'date-west', 'date-last']];
        yield 'no matching days' => ['date_from=2028-03-02&date_to=2028-03-03', []];
    }

    #[DataProvider('invalidBounds')]
    #[TestDox('Некорректные даты и обратный диапазон возвращают 422 с invalid_event_query')]
    public function testInvalidDate(string $query): void
    {
        $client = self::createClient();
        $client->request('GET', '/api/v1/ru/events?'.$query);
        self::assertResponseStatusCodeSame(422);
        $body = json_decode($client->getResponse()->getContent(), false, 512, JSON_THROW_ON_ERROR);
        self::assertSame('invalid_event_query', $body->error->code);
        self::assertIsObject($body->error->details);
    }

    public static function invalidBounds(): iterable
    {
        yield 'empty' => ['date_from='];
        yield 'non-leap year' => ['date_to=2027-02-29'];
        yield 'century non-leap year' => ['date_to=1900-02-29'];
        yield 'impossible day' => ['date_to=2028-04-31'];
        yield 'impossible month' => ['date_from=2028-13-01'];
        yield 'year zero' => ['date_from=0000-01-01'];
        yield 'five-digit year' => ['date_to=10000-01-01'];
        yield 'un-padded date' => ['date_from=2028-2-29'];
        yield 'timestamp' => ['date_to=2028-02-29T12%3A00%3A00Z'];
        yield 'reverse range' => ['date_from=2028-03-01&date_to=2028-02-29'];
        yield 'array' => ['date_from%5B%5D=2028-02-29'];
    }
}
