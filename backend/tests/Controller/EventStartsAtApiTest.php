<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

#[TestDox('Время начала события в его часовом поясе')]
final class EventStartsAtApiTest extends WebTestCase
{
    #[DataProvider('startTimes')]
    #[TestDox('Каталог и детали возвращают startsAt в часовом поясе события с сохранением момента времени')]
    public function testCatalogAndDetailsUseTheEventTimezone(string $stored, string $timezone, string $expected): void
    {
        $client = self::createClient();
        $client->disableReboot();
        $db = self::getContainer()->get(Connection::class);
        $db->beginTransaction();
        try {
            $db->insert('event_content', [
                'source_id' => 'event-start-time', 'title' => 'Event', 'description' => '',
                'starts_at' => $stored, 'timezone' => $timezone, 'capacity' => 1,
                'published' => 'true', 'city_code' => 'event-start-time',
            ]);
            foreach (['/api/v1/ru/events/event-start-time', '/api/v1/ru/events?city=event-start-time'] as $path) {
                $client->request('GET', $path);
                self::assertResponseStatusCodeSame(200);
                $body = json_decode($client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
                $event = $body['event'] ?? $body['items'][0];
                self::assertSame($expected, $event['startsAt']);
                self::assertSame($timezone, $event['timezone']);
                self::assertArrayHasKey('endsAt', $event);
                self::assertNull($event['endsAt']);
                self::assertSame((new \DateTimeImmutable($stored))->getTimestamp(), (new \DateTimeImmutable($event['startsAt']))->getTimestamp());
            }
            $end = (new \DateTimeImmutable($stored))->modify('+2 hours')->format(\DateTimeInterface::RFC3339);
            $db->executeStatement("UPDATE event_content SET ends_at = ? WHERE source_id = 'event-start-time'", [$end]);
            foreach (['ru', 'en'] as $locale) {
                foreach (['/api/v1/'.$locale.'/events/event-start-time', '/api/v1/'.$locale.'/events?city=event-start-time'] as $path) {
                    $client->request('GET', $path);
                    self::assertResponseStatusCodeSame(200);
                    $body = json_decode($client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
                    $event = $body['event'] ?? $body['items'][0];
                    self::assertSame((new \DateTimeImmutable($end))->setTimezone(new \DateTimeZone($timezone))->format(\DateTimeInterface::RFC3339), $event['endsAt']);
                    self::assertArrayNotHasKey('duration', $event);
                }
            }
        } finally {
            $db->rollBack();
        }
    }

    public static function startTimes(): iterable
    {
        yield 'fractional offset and next day' => ['2030-01-01T23:30:15Z', 'Asia/Kolkata', '2030-01-02T05:00:15+05:30'];
        yield 'winter offset' => ['2030-01-20T12:00:00+03:00', 'Europe/Berlin', '2030-01-20T10:00:00+01:00'];
        yield 'summer offset' => ['2030-07-20T12:00:00+03:00', 'Europe/Berlin', '2030-07-20T11:00:00+02:00'];
        yield 'DST changes between start and end' => ['2030-03-31T00:30:00Z', 'Europe/Berlin', '2030-03-31T01:30:00+01:00'];
    }
}
