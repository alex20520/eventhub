<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Tests\Contract\ApiAssertions;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class EventRelatedLocalizationApiTest extends WebTestCase
{
    use ApiAssertions;

    public function testReadyRelatedFieldsNeverWriteFallbackOrExposeRawTranslations(): void
    {
        $client = self::createClient();
        $client->disableReboot();
        $db = self::getContainer()->get(Connection::class);
        $db->beginTransaction();
        try {
            $db->executeStatement("INSERT INTO venue (source_id, source_version, name, name_en, address, address_en, city_code) VALUES ('related-api-venue', 1, 'Площадка', null, 'Адрес', 'English address', 'venue-city')");
            $db->executeStatement("INSERT INTO event_content (source_id, title, description, starts_at, timezone, capacity, venue_id, city_code) VALUES ('related-api', 'Event', '', '2030-01-01T12:00:00Z', 'UTC', 10, 'related-api-venue', 'moscow')");
            $speakers = [
                ['related-api-0', 'Имя', 'Name', 'Биография', null],
                ['related-api-1', 'Без перевода', null, null, null],
                ['related-api-2', 'Не показывать', '', 'Не показывать', ''],
            ];
            foreach ($speakers as $position => [$id, $ru, $en, $bioRu, $bioEn]) {
                $db->insert('speaker', ['source_id' => $id, 'source_version' => 1, 'name' => $ru, 'name_en' => $en, 'bio_ru' => $bioRu, 'bio_en' => $bioEn]);
                $db->insert('event_speaker', ['event_id' => 'related-api', 'speaker_id' => $id, 'position' => $position]);
            }
            $before = $db->fetchAllAssociative("SELECT * FROM speaker WHERE source_id LIKE 'related-api-%' ORDER BY source_id");
            $beforeVenue = $db->fetchAssociative("SELECT * FROM venue WHERE source_id = 'related-api-venue'");
            foreach (['ru', 'en'] as $locale) {
                $client->request('GET', '/api/v1/events/related-api?locale='.$locale);
                $this->assertJsonResponse($client->getResponse(), 200, 'EventResponse');
                $event = json_decode($client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR)['event'];
                self::assertSame(['name' => 'Площадка', 'address' => $locale === 'en' ? 'English address' : 'Адрес'], $event['venue']);
                self::assertSame('moscow', $event['city']['code']);
                foreach ($speakers as $position => [$id, $ru, $en, $bioRu, $bioEn]) {
                    self::assertSame([
                        'sourceId' => $id, 'position' => $position,
                        'name' => ($locale === 'en' ? $en : null) ?? $ru,
                        'bio' => ($locale === 'en' ? $bioEn : null) ?? $bioRu,
                    ], $event['speakers'][$position]);
                }
            }
            self::assertSame($before, $db->fetchAllAssociative("SELECT * FROM speaker WHERE source_id LIKE 'related-api-%' ORDER BY source_id"));
            self::assertSame($beforeVenue, $db->fetchAssociative("SELECT * FROM venue WHERE source_id = 'related-api-venue'"));
            $db->executeStatement("UPDATE speaker SET name = 'Changed RU' WHERE source_id = 'related-api-1'");
            $client->request('GET', '/api/v1/events/related-api?locale=en');
            $event = json_decode($client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR)['event'];
            self::assertSame('Changed RU', $event['speakers'][1]['name']);
            self::assertNull($db->fetchOne("SELECT name_en FROM speaker WHERE source_id = 'related-api-1'"));
            $db->executeStatement("UPDATE venue SET name_en = '', address_en = null WHERE source_id = 'related-api-venue'");
            $client->request('GET', '/api/v1/events/related-api?locale=en');
            self::assertSame(['name' => '', 'address' => 'Адрес'], json_decode($client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR)['event']['venue']);
            $db->executeStatement("UPDATE event_content SET venue_id = null WHERE source_id = 'related-api'");
            $client->request('GET', '/api/v1/events/related-api?locale=en');
            self::assertNull(json_decode($client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR)['event']['venue']);
        } finally {
            $db->rollBack();
        }
    }
}
