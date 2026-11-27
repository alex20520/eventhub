<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

#[TestDox('Локализация биографий спикеров')]
final class EventSpeakerBioApiTest extends WebTestCase
{
    #[DataProvider('locales')]
    #[TestDox('Биография каждого спикера локализуется без изменения порядка и исходных полей')]
    public function testLocalizesEachSpeakerWithoutChangingOriginalFields(string $query, array $bios): void
    {
        $client = self::createClient();
        $db = self::getContainer()->get(Connection::class);
        $db->beginTransaction();
        try {
            $db->executeStatement("INSERT INTO event_content (source_id, title, description, starts_at, timezone, capacity, published)
                VALUES ('speaker-bio-test', 'Event', '', '2030-01-01T12:00:00Z', 'UTC', 1, true)");
            $speakers = [
                ['bio-translated', 'Anna', 'Русская биография', 'English bio'],
                ['bio-fallback', 'Boris', 'Только русский', null],
                ['bio-empty', 'Clara', 'Не подставлять', ''],
                ['bio-absent', 'David', null, null],
            ];
            foreach (array_reverse($speakers, true) as $position => [$id, $name, $ru, $en]) {
                $db->insert('speaker', ['source_id' => $id, 'source_version' => 1, 'name' => $name, 'bio_ru' => $ru, 'bio_en' => $en]);
                $db->insert('event_speaker', ['event_id' => 'speaker-bio-test', 'speaker_id' => $id, 'position' => $position]);
            }
            $client->request('GET', '/api/v1/events/speaker-bio-test'.$query);
            self::assertResponseStatusCodeSame(200);
            $actual = json_decode($client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR)['event']['speakers'];
            self::assertCount(count($speakers), $actual);
            foreach ($speakers as $position => [$id, $name, $ru, $en]) {
                foreach (['sourceId' => $id, 'position' => $position, 'name' => $name, 'bio' => $bios[$position]] as $field => $expected) {
                    self::assertArrayHasKey($field, $actual[$position]);
                    self::assertSame($expected, $actual[$position][$field]);
                }
                self::assertArrayNotHasKey('bioRu', $actual[$position]);
                self::assertArrayNotHasKey('bioEn', $actual[$position]);
                self::assertSame(['bio_ru' => $ru, 'bio_en' => $en], $db->fetchAssociative('SELECT bio_ru, bio_en FROM speaker WHERE source_id = ?', [$id]));
            }
        } finally {
            $db->rollBack();
        }
    }

    public static function locales(): iterable
    {
        yield 'Russian default' => ['', ['Русская биография', 'Только русский', 'Не подставлять', null]];
        yield 'English with fallback' => ['?locale=en', ['English bio', 'Только русский', '', null]];
    }
}
