<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class EventApiTest extends WebTestCase
{
    public function testHealth(): void
    {
        $client = self::createClient();
        $client->request('GET', '/health');
        self::assertResponseIsSuccessful();
        self::assertJsonStringEqualsJsonString('{"status":"ok"}', $client->getResponse()->getContent());
    }

    public function testDatabaseReadiness(): void
    {
        $client = self::createClient();
        $client->request('GET', '/ready');
        self::assertResponseIsSuccessful();
        self::assertJsonStringEqualsJsonString('{"status":"ready","database":"ok"}', $client->getResponse()->getContent());
    }

    public function testMissingEvent(): void
    {
        $client = self::createClient();
        $client->request('GET', '/api/v1/events/not-an-existing-source');
        self::assertResponseStatusCodeSame(404);
        self::assertJsonStringEqualsJsonString('{"error":"event_not_found"}', $client->getResponse()->getContent());
    }

    public function testImportedEvent(): void
    {
        $client = self::createClient();
        $client->request('GET', '/api/v1/events/1');
        self::assertResponseIsSuccessful();
        $data = json_decode($client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame(1, $data['schemaVersion']);
        self::assertSame('1', $data['event']['sourceId']);
        self::assertNotEmpty($data['event']['title']);
        self::assertIsInt($data['event']['capacity']);
        self::assertGreaterThanOrEqual(0, $data['event']['capacity']);
        self::assertArrayHasKey('startsAt', $data['event']);
        self::assertArrayHasKey('timezone', $data['event']);
    }
}
