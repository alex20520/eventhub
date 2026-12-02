<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Tests\Contract\ApiAssertions;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

#[TestDox('HTTP API события и готовность приложения')]
final class EventApiTest extends WebTestCase
{
    use ApiAssertions;

    #[TestDox('Документация описывает getEvent, OpenAPI 3.2, ответы 200/401/404, необязательный Bearer и path-локаль')]
    public function testDocumentationDescribesOnlyImplementedEventOperation(): void
    {
        $client = self::createClient();
        $client->request('GET', '/api/doc.json');

        self::assertResponseIsSuccessful();
        $document = json_decode($client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
        $operation = $document['paths']['/api/v1/{locale}/events/{sourceId}']['get'];
        self::assertSame('3.2.0', $document['openapi']);
        self::assertSame('getEvent', $operation['operationId']);
        self::assertSame(['200', '401', '404'], array_map('strval', array_keys($operation['responses'])));
        self::assertSame([[], ['bearerAuth' => []]], $operation['security']);
        self::assertSame('#/components/schemas/ErrorResponse', $operation['responses'][401]['content']['application/json']['schema']['$ref']);
        self::assertSame(['Bearer'], $operation['responses'][401]['headers']['WWW-Authenticate']['schema']['enum']);
        foreach ($operation['responses'] as $response) {
            self::assertSame(['no-store, private'], $response['headers']['Cache-Control']['schema']['enum']);
        }
        self::assertSame([
            ['$ref' => '#/components/schemas/EventResponse'],
            ['$ref' => '#/components/schemas/EventUnpublished'],
        ], $operation['responses'][200]['content']['application/json']['schema']['oneOf']);
        self::assertSame('#/components/schemas/LegacyEventNotFound', $operation['responses'][404]['content']['application/json']['schema']['$ref']);
        $parameters = array_column($operation['parameters'], null, 'name');
        self::assertSame(['locale', 'sourceId'], array_keys($parameters));
        foreach ($parameters as $parameter) {
            self::assertSame('path', $parameter['in']);
            self::assertTrue($parameter['required']);
        }
        self::assertSame(['ru', 'en'], $parameters['locale']['schema']['enum']);
        self::assertEqualsCanonicalizing(['schemaVersion', 'event'], $document['components']['schemas']['EventResponse']['required']);
        $full = $document['components']['schemas']['EventResponse'];
        self::assertFalse($full['additionalProperties']);
        self::assertSame([1], $full['properties']['schemaVersion']['enum']);
        self::assertSame(['unpublished'], $full['properties']['status']['enum']);
        self::assertNotContains('status', $full['required']);
        $neutral = $document['components']['schemas']['EventUnpublished'];
        self::assertEqualsCanonicalizing(['schemaVersion', 'status'], $neutral['required']);
        self::assertEqualsCanonicalizing(['schemaVersion', 'status'], array_keys($neutral['properties']));
        self::assertFalse($neutral['additionalProperties']);
        self::assertSame([1], $neutral['properties']['schemaVersion']['enum']);
        self::assertSame(['unpublished'], $neutral['properties']['status']['enum']);
        self::assertSame(['error'], $document['components']['schemas']['LegacyEventNotFound']['required']);
    }

    #[TestDox('GET /health возвращает успешный ответ со статусом ok')]
    public function testHealth(): void
    {
        $client = self::createClient();
        $client->request('GET', '/health');
        self::assertResponseIsSuccessful();
        self::assertJsonStringEqualsJsonString('{"status":"ok"}', $client->getResponse()->getContent());
    }

    #[TestDox('При доступной БД GET /ready возвращает успешный ответ ready/database=ok')]
    public function testDatabaseReadiness(): void
    {
        $client = self::createClient();
        $client->request('GET', '/ready');
        self::assertResponseIsSuccessful();
        self::assertJsonStringEqualsJsonString('{"status":"ready","database":"ok"}', $client->getResponse()->getContent());
    }

    #[TestDox('При ошибке соединения с БД GET /ready возвращает 503 и unavailable')]
    public function testUnavailableDatabaseReadiness(): void
    {
        $client = self::createClient();
        $connection = self::createMock(Connection::class);
        $connection->expects(self::once())->method('executeQuery')->willThrowException(new \RuntimeException('Database unavailable'));
        self::getContainer()->set(Connection::class, $connection);

        $client->request('GET', '/ready');

        self::assertResponseStatusCodeSame(503);
        self::assertJsonStringEqualsJsonString('{"status":"unavailable","database":"unavailable"}', $client->getResponse()->getContent());
    }

    #[TestDox('Неизвестный sourceId возвращает 404 с error=event_not_found и соответствует OpenAPI')]
    public function testMissingEvent(): void
    {
        $client = self::createClient();
        $client->request('GET', '/api/v1/ru/events/not-an-existing-source');
        self::assertResponseStatusCodeSame(404);
        $this->assertJsonResponse($client->getResponse(), 404, 'LegacyEventNotFound');
        self::assertJsonStringEqualsJsonString('{"error":"event_not_found"}', $client->getResponse()->getContent());
    }

    #[TestDox('Снятое с публикации событие возвращает гостю нейтральный 200 без закрытых полей')]
    public function testUnpublishedEventIsHiddenFromGuest(): void
    {
        $client = self::createClient();
        $db = self::getContainer()->get(Connection::class);
        $db->beginTransaction();
        try {
            $id = 'hidden-'.bin2hex(random_bytes(8));
            $db->executeStatement("INSERT INTO event_content (source_id,title,description,starts_at,timezone,capacity,published) VALUES (?, 'Private', 'Private details', CURRENT_TIMESTAMP, 'UTC', 1, false)", [$id]);
            $client->request('GET', '/api/v1/ru/events/'.$id);
            $this->assertJsonResponse($client->getResponse(), 200, 'EventUnpublished');
            self::assertSame(['schemaVersion' => 1, 'status' => 'unpublished'], json_decode($client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR));
        } finally {
            $db->rollBack();
        }
    }

    #[TestDox('Импортированное событие возвращается по HTTP с обязательными полями и соответствует OpenAPI')]
    public function testImportedEvent(): void
    {
        // Any imported event works: element IDs depend on the source database.
        $client = self::createClient();
        $sourceId = $client->getContainer()->get(Connection::class)->fetchOne('SELECT source_id FROM event_content WHERE published ORDER BY source_id LIMIT 1');
        self::assertNotNull($sourceId, 'Run the Bitrix sync import before the API tests');
        $client->request('GET', '/api/v1/ru/events/'.$sourceId);
        self::assertResponseIsSuccessful();
        $this->assertJsonResponse($client->getResponse(), 200, 'EventResponse');
        $data = json_decode($client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame(1, $data['schemaVersion']);
        self::assertSame((string) $sourceId, $data['event']['sourceId']);
        self::assertNotEmpty($data['event']['title']);
        self::assertIsInt($data['event']['capacity']);
        self::assertGreaterThanOrEqual(0, $data['event']['capacity']);
        self::assertArrayHasKey('startsAt', $data['event']);
        self::assertArrayHasKey('timezone', $data['event']);
        foreach (['description', 'body', 'city', 'topic', 'endsAt', 'programmeItems', 'speakers', 'venue', 'availability'] as $field) {
            self::assertArrayHasKey($field, $data['event']);
        }
        foreach (['titleEn', 'descriptionEn', 'programme'] as $field) {
            self::assertArrayNotHasKey($field, $data['event']);
        }
    }
}
