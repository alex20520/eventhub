<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

#[TestDox('Запрет кэширования ответов API деталей события')]
final class EventDetailsCacheApiTest extends WebTestCase
{
    #[DataProvider('responses')]
    #[TestDox('Ответы деталей события содержат Cache-Control: no-store')]
    public function testDetailsAreNotStored(string $method, string $suffix, int $status): void
    {
        $client = self::createClient();
        $db = self::getContainer()->get(Connection::class);
        $db->beginTransaction();
        try {
            $db->executeStatement("INSERT INTO event_content (source_id, title, description, starts_at, timezone, capacity, published)
                VALUES ('event-details-cache', 'Event', '', '2030-01-01T12:00:00Z', 'UTC', 1, true)");
            $client->request($method, '/api/v1/events/event-details-cache'.$suffix);
            self::assertResponseStatusCodeSame($status);
            self::assertTrue($client->getResponse()->headers->hasCacheControlDirective('no-store'));
        } finally {
            $db->rollBack();
        }
    }

    public static function responses(): iterable
    {
        yield 'details' => ['GET', '', 200];
        yield 'head' => ['HEAD', '', 200];
        yield 'unknown' => ['GET', '-missing', 404];
        yield 'invalid locale' => ['GET', '?locale[]=en', 422];
    }
}
