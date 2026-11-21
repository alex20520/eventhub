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

    #[TestDox('Документация содержит только getEvent, OpenAPI 3.2, ответы 200/404 и обязательные поля')]
    public function testDocumentationDescribesOnlyImplementedEventOperation(): void
    {
        $client = self::createClient();
        $client->request('GET', '/api/doc.json');

        self::assertResponseIsSuccessful();
        $document = json_decode($client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('3.2.0', $document['openapi']);
        self::assertSame(['/api/v1/events/{sourceId}'], array_keys($document['paths']));
        self::assertSame('getEvent', $document['paths']['/api/v1/events/{sourceId}']['get']['operationId']);
        self::assertSame(['200', '404'], array_map('strval', array_keys($document['paths']['/api/v1/events/{sourceId}']['get']['responses'])));
        self::assertSame('#/components/schemas/EventResponse', $document['paths']['/api/v1/events/{sourceId}']['get']['responses'][200]['content']['application/json']['schema']['$ref']);
        self::assertSame('#/components/schemas/LegacyEventNotFound', $document['paths']['/api/v1/events/{sourceId}']['get']['responses'][404]['content']['application/json']['schema']['$ref']);
        self::assertEqualsCanonicalizing(['schemaVersion', 'event'], $document['components']['schemas']['EventResponse']['required']);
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
        $client->request('GET', '/api/v1/events/not-an-existing-source');
        self::assertResponseStatusCodeSame(404);
        $this->assertJsonResponse($client->getResponse(), 404, 'LegacyEventNotFound');
        self::assertJsonStringEqualsJsonString('{"error":"event_not_found"}', $client->getResponse()->getContent());
    }

    #[TestDox('Импортированное событие возвращается по HTTP с обязательными полями и соответствует OpenAPI')]
    public function testImportedEvent(): void
    {
        $client = self::createClient();
        $client->request('GET', '/api/v1/events/1');
        self::assertResponseIsSuccessful();
        $this->assertJsonResponse($client->getResponse(), 200, 'EventResponse');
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
