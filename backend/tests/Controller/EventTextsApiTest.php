<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Tests\Contract\ApiAssertions;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class EventTextsApiTest extends WebTestCase
{
    use ApiAssertions;

    public function testIndependentSummariesBodiesAndIdenticalLocaleShape(): void
    {
        $client = self::createClient();
        $client->disableReboot();
        $db = self::getContainer()->get(Connection::class);
        $db->beginTransaction();
        try {
            $db->executeStatement("INSERT INTO event_content (source_id, title, description, summary, starts_at, timezone, capacity, city_code) VALUES ('texts-api', 'Legacy', 'Legacy body', 'Legacy summary', '2030-01-01T12:00:00Z', 'UTC', 10, 'texts-api')");
            $db->executeStatement("INSERT INTO event_translation (event_id, locale, title, description, summary) VALUES ('texts-api', 'ru', 'Название', 'Полный текст', 'Краткое описание'), ('texts-api', 'en', null, 'English body', null)");
            $before = $db->fetchAllAssociative("SELECT * FROM event_translation WHERE event_id = 'texts-api' ORDER BY locale");
            $keys = null;
            foreach (['ru', 'en'] as $locale) {
                $client->request('GET', '/api/v1/events/texts-api?locale='.$locale);
                $this->assertJsonResponse($client->getResponse(), 200, 'EventResponse');
                $event = json_decode($client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR)['event'];
                self::assertSame('Краткое описание', $event['description']);
                self::assertSame($locale === 'en' ? 'English body' : 'Полный текст', $event['body']);
                self::assertSame('Название', $event['title']);
                $keys ??= array_keys($event);
                self::assertSame($keys, array_keys($event));
                foreach (['titleEn', 'descriptionEn', 'translations', 'programme'] as $field) {
                    self::assertArrayNotHasKey($field, $event);
                }
                $client->request('GET', '/api/v1/events?city=texts-api&locale='.$locale);
                $this->assertJsonResponse($client->getResponse(), 200, 'EventCatalogResponse');
                $item = json_decode($client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR)['items'][0];
                self::assertSame('Краткое описание', $item['description']);
                self::assertArrayNotHasKey('body', $item);
            }
            self::assertSame($before, $db->fetchAllAssociative("SELECT * FROM event_translation WHERE event_id = 'texts-api' ORDER BY locale"));
            $db->executeStatement("UPDATE event_translation SET summary = '', description = null WHERE event_id = 'texts-api' AND locale = 'en'");
            $client->request('GET', '/api/v1/events/texts-api?locale=en');
            $event = json_decode($client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR)['event'];
            self::assertSame('', $event['description']);
            self::assertSame('Полный текст', $event['body']);
            $db->executeStatement("UPDATE event_translation SET summary = null, description = null WHERE event_id = 'texts-api'");
            $client->request('GET', '/api/v1/events/texts-api?locale=en');
            $event = json_decode($client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR)['event'];
            self::assertSame('', $event['description']);
            self::assertSame('', $event['body']);
        } finally {
            $db->rollBack();
        }
    }
}
