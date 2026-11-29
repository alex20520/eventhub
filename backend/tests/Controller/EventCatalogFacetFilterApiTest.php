<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

#[TestDox('Коды города и темы применяются к опубликованным событиям')]
final class EventCatalogFacetFilterApiTest extends WebTestCase
{
    #[DataProvider('filters')]
    #[TestDox('Фильтры города и темы пересекаются и исключают неопубликованные события')]
    public function testFilters(string $query, array $ids): void
    {
        $client = self::createClient();
        $db = self::getContainer()->get(Connection::class);
        $db->beginTransaction();
        try {
            $db->executeStatement('UPDATE event_content SET published = false WHERE published');
            foreach ([
                ['facet-a', 'msk', 'tech', 'true'],
                ['facet-b', 'msk', 'art', 'true'],
                ['facet-c', 'spb', 'tech', 'true'],
                ['facet-d', 'msk', 'tech', 'false'],
            ] as $row) {
                $db->executeStatement("INSERT INTO event_content (source_id, city_code, topic_code, published,
                    title, description, starts_at, timezone, capacity)
                    VALUES (?, ?, ?, ?, 'Event', '', '2030-01-01T12:00:00Z', 'UTC', 1)", $row);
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

    public static function filters(): iterable
    {
        yield 'city only' => ['city=msk', ['facet-a', 'facet-b']];
        yield 'topic only' => ['topic=tech', ['facet-a', 'facet-c']];
        yield 'intersection' => ['city=msk&topic=tech', ['facet-a']];
        yield 'case sensitive' => ['city=MSK', []];
        yield 'unknown topic' => ['topic=absent', []];
        yield 'empty city' => ['city=', []];
        yield 'empty topic' => ['topic=', []];
    }

    #[DataProvider('invalidFilters')]
    #[TestDox('Массив вместо строкового кода города или темы возвращает 422')]
    public function testArrayIsRejected(string $query): void
    {
        $client = self::createClient();
        $client->request('GET', '/api/v1/ru/events?'.$query);
        self::assertResponseStatusCodeSame(422);
        $body = json_decode($client->getResponse()->getContent(), false, 512, JSON_THROW_ON_ERROR);
        self::assertSame('invalid_event_query', $body->error->code);
        self::assertIsObject($body->error->details);
    }

    public static function invalidFilters(): iterable
    {
        yield 'city array' => ['city%5B%5D=msk'];
        yield 'topic object' => ['topic%5Bcode%5D=tech'];
    }
}
