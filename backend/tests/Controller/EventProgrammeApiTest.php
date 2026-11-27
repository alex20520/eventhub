<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Tests\Contract\ApiAssertions;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

#[TestDox('Структурированная программа публичного события')]
final class EventProgrammeApiTest extends WebTestCase
{
    use ApiAssertions;

    public static function emptyProgrammes(): iterable
    {
        yield 'missing structure' => [null];
        yield 'explicit empty list' => [[]];
    }

    #[DataProvider('emptyProgrammes')]
    public function testLegacyTextIsNeverReturned(?array $items): void
    {
        $this->withEvent($items, function ($client) use ($items): void {
            foreach (['ru', 'en'] as $locale) {
                $client->request('GET', '/api/v1/events/programme-test?locale='.$locale);
                $this->assertJsonResponse($client->getResponse(), 200, 'EventResponse');
                $body = json_decode($client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
                self::assertSame(1, $body['schemaVersion']);
                self::assertArrayHasKey('programmeItems', $body['event']);
                self::assertSame($items, $body['event']['programmeItems']);
                self::assertArrayNotHasKey('programme', $body['event']);
            }
        });
    }

    public function testIndependentTranslationsTimezoneAndEditorialOrder(): void
    {
        $items = [
            ['id' => 'late', 'startsAt' => '2030-01-02T23:30:00Z', 'translations' => ['ru' => ['title' => 'Поздний доклад', 'description' => 'Описание'], 'en' => ['title' => 'Late talk', 'description' => null]]],
            ['id' => 'early', 'startsAt' => '2030-01-01T21:00:00Z', 'translations' => ['ru' => ['title' => 'Ранний доклад', 'description' => null], 'en' => ['title' => '', 'description' => '']]],
            ['id' => 'same', 'startsAt' => '2030-01-01T21:00:00Z', 'translations' => ['ru' => ['title' => 'Без EN', 'description' => null]]],
        ];
        $this->withEvent($items, function ($client) use ($items): void {
            foreach (['ru', 'en'] as $locale) {
                $client->request('GET', '/api/v1/events/programme-test?locale='.$locale);
                $this->assertJsonResponse($client->getResponse(), 200, 'EventResponse');
                $event = json_decode($client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR)['event'];
                self::assertArrayNotHasKey('programme', $event);
                self::assertSame(['late', 'early', 'same'], array_column($event['programmeItems'], 'id'));
                self::assertSame(['2030-01-03T02:30:00+03:00', '2030-01-02T00:00:00+03:00', '2030-01-02T00:00:00+03:00'], array_column($event['programmeItems'], 'startsAt'));
                self::assertSame($locale === 'en' ? ['Late talk', '', 'Без EN'] : ['Поздний доклад', 'Ранний доклад', 'Без EN'], array_column($event['programmeItems'], 'title'));
                self::assertSame($locale === 'en' ? ['Описание', '', null] : ['Описание', null, null], array_column($event['programmeItems'], 'description'));
                foreach ($event['programmeItems'] as $item) {
                    self::assertSame(['id', 'startsAt', 'title', 'description'], array_keys($item));
                }
            }
            $db = self::getContainer()->get(Connection::class);
            self::assertEquals($items, json_decode($db->fetchOne("SELECT programme_items FROM event_content WHERE source_id = 'programme-test'"), true, 512, JSON_THROW_ON_ERROR));
        });
    }

    public static function programmeTimes(): iterable
    {
        yield 'local year above 9999' => ['9999-12-31T23:59:59-12:00', 'UTC', '9999-12-31T23:59:59-12:00'];
        yield 'local year below 0001' => ['0001-01-01T00:00:00+14:00', 'UTC', '0001-01-01T00:00:00+14:00'];
        yield 'historical offset with seconds' => ['0001-01-01T00:00:00Z', 'Europe/Moscow', '0001-01-01T00:00:00Z'];
        yield 'historical offset with non-UTC source' => ['1900-01-01T00:00:00+05:30', 'Europe/Moscow', '1900-01-01T00:00:00+05:30'];
        yield 'representable lower boundary' => ['0001-01-01T00:00:00Z', 'UTC', '0001-01-01T00:00:00+00:00'];
        yield 'representable upper boundary' => ['9999-12-31T12:00:00Z', 'Europe/Moscow', '9999-12-31T15:00:00+03:00'];
    }

    #[DataProvider('programmeTimes')]
    #[TestDox('Программа сохраняет точный момент и RFC3339 на границах лет и исторических смещениях')]
    public function testProgrammeTimesPreserveTheInstant(string $source, string $timezone, string $expected): void
    {
        $items = [['id' => 'boundary', 'startsAt' => $source, 'translations' => ['ru' => ['title' => 'Доклад', 'description' => null]]]];
        $this->withEvent($items, function ($client) use ($items, $source, $expected): void {
            foreach (['ru', 'en'] as $locale) {
                $client->request('GET', '/api/v1/events/programme-test?locale='.$locale);
                $this->assertJsonResponse($client->getResponse(), 200, 'EventResponse');
                $event = json_decode($client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR)['event'];
                self::assertSame($expected, $event['programmeItems'][0]['startsAt']);
                self::assertSame((new \DateTimeImmutable($source))->getTimestamp(), (new \DateTimeImmutable($event['programmeItems'][0]['startsAt']))->getTimestamp());
                self::assertArrayNotHasKey('programme', $event);
            }
            $db = self::getContainer()->get(Connection::class);
            self::assertEquals($items, json_decode($db->fetchOne("SELECT programme_items FROM event_content WHERE source_id = 'programme-test'"), true, 512, JSON_THROW_ON_ERROR));
        }, $timezone);
    }

    private function withEvent(?array $items, callable $check, string $timezone = 'Europe/Moscow'): void
    {
        $client = self::createClient();
        $client->disableReboot();
        $db = self::getContainer()->get(Connection::class);
        $db->beginTransaction();
        try {
            $db->executeStatement("INSERT INTO event_content (source_id, title, description, starts_at, timezone, capacity, published, programme_items)
                VALUES ('programme-test', 'Event', '', '2030-01-01T12:00:00Z', ?, 1, true, ?)", [$timezone, $items === null ? null : json_encode($items, JSON_THROW_ON_ERROR)]);
            $db->executeStatement("INSERT INTO event_translation (event_id, locale, programme) VALUES ('programme-test', 'ru', 'Legacy RU'), ('programme-test', 'en', 'Legacy EN')");
            $check($client);
        } finally {
            $db->rollBack();
        }
    }
}
