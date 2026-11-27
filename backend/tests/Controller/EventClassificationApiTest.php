<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Tests\Contract\ApiAssertions;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class EventClassificationApiTest extends WebTestCase
{
    use ApiAssertions;

    public function testCatalogDetailsAndIndependentChoicesUseOneDictionary(): void
    {
        $client = self::createClient();
        $client->disableReboot();
        $db = self::getContainer()->get(Connection::class);
        $db->beginTransaction();
        try {
            $db->executeStatement('UPDATE event_content SET published = false');
            foreach ([
                ['classification-known', 'saint-petersburg', 'backend', true],
                ['classification-online', 'online', '', true],
                ['classification-unknown', 'new-city', 'new-topic', true],
                ['classification-empty', '', '', true],
                ['classification-hidden', 'hidden-city', 'hidden-topic', false],
            ] as [$id, $city, $topic, $published]) {
                $db->insert('event_content', [
                    'source_id' => $id, 'title' => 'Event', 'description' => '',
                    'starts_at' => '2030-01-01T12:00:00Z', 'timezone' => 'UTC', 'capacity' => 10,
                    'published' => $published ? 'true' : 'false', 'city_code' => $city, 'topic_code' => $topic,
                ]);
            }
            foreach (['ru', 'en'] as $locale) {
                $client->request('GET', '/api/v1/events?locale='.$locale);
                $this->assertJsonResponse($client->getResponse(), 200, 'EventCatalogResponse');
                $catalog = json_decode($client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
                $filters = $catalog['filters'];
                foreach (['cities', 'topics'] as $kind) {
                    $codes = array_column($filters[$kind], 'code');
                    $sorted = array_values(array_unique($codes));
                    sort($sorted, SORT_STRING);
                    self::assertSame($sorted, $codes);
                    self::assertNotContains('hidden-city', $codes);
                    self::assertNotContains('hidden-topic', $codes);
                }
                foreach ($catalog['items'] as $item) {
                    $client->request('GET', '/api/v1/events/'.$item['sourceId'].'?locale='.$locale);
                    $this->assertJsonResponse($client->getResponse(), 200, 'EventResponse');
                    $event = json_decode($client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR)['event'];
                    foreach (['city' => 'cities', 'topic' => 'topics'] as $field => $kind) {
                        self::assertSame($item[$field], $event[$field]);
                        if ($item[$field] !== null) {
                            self::assertContains($item[$field], $filters[$kind]);
                        }
                    }
                    if ($item['sourceId'] === 'classification-known') {
                        self::assertSame(['code' => 'saint-petersburg', 'name' => $locale === 'ru' ? 'Санкт-Петербург' : 'Saint Petersburg'], $event['city']);
                        self::assertSame(['code' => 'backend', 'name' => $locale === 'ru' ? 'Бэкенд' : 'Backend'], $event['topic']);
                    }
                    if ($item['sourceId'] === 'classification-online') {
                        self::assertSame($locale === 'ru' ? 'Онлайн' : 'Online', $event['city']['name']);
                        self::assertNull($event['topic']);
                    }
                    if ($item['sourceId'] === 'classification-unknown') {
                        self::assertSame(['code' => 'new-city', 'name' => 'new-city'], $event['city']);
                        self::assertSame(['code' => 'new-topic', 'name' => 'new-topic'], $event['topic']);
                    }
                    if ($item['sourceId'] === 'classification-empty') {
                        self::assertNull($event['city']);
                        self::assertNull($event['topic']);
                    }
                }
                foreach (['&page=99', '&query=no-match', '&city=missing', '&topic=', '&city=new-city&page_size=1'] as $query) {
                    $client->request('GET', '/api/v1/events?locale='.$locale.$query);
                    self::assertResponseStatusCodeSame(200);
                    $filtered = json_decode($client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
                    self::assertSame($filters, $filtered['filters']);
                }
            }
        } finally {
            $db->rollBack();
        }
    }
}
