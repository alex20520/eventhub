<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\Assert;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Yaml\Yaml;

#[TestDox('Контракт входных данных API аутентификации')]
final class IdentityInputContractTest extends WebTestCase
{
    #[TestDox('Обязательные поля с лишним полем roles отклоняются')]
    #[DataProvider('authRequests')]
    public function testExtraRolesFieldIsRejected(string $route, array $validBody, string $expectedCode): void
    {
        $client = static::createClient();
        $client->request(
            'POST',
            $route,
            server: ['CONTENT_TYPE' => 'application/json'],
            content: json_encode($validBody + ['roles' => ['ROLE_ADMIN']], JSON_THROW_ON_ERROR),
        );

        $response = $client->getResponse();
        Assert::assertSame(Response::HTTP_UNPROCESSABLE_ENTITY, $response->getStatusCode(), 'Unexpected HTTP status');
        Assert::assertSame('application/json', $this->responseMediaType($response), 'Unexpected response Content-Type');

        $payload = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);
        Assert::assertIsArray($payload);
        Assert::assertSame($expectedCode, $payload['error']['code'] ?? null, 'Unexpected error.code');
    }

    #[TestDox('OpenAPI запрещает дополнительные поля в обоих запросах')]
    #[DataProvider('requestSchemas')]
    public function testRequestSchemaForbidsAdditionalProperties(string $route): void
    {
        $schema = $this->requestBodySchema($route);

        Assert::assertArrayHasKey(
            'additionalProperties',
            $schema,
            sprintf('Request body schema for %s must declare additionalProperties.', $route),
        );
        Assert::assertFalse(
            $schema['additionalProperties'],
            sprintf('Request body schema for %s must forbid additional properties.', $route),
        );
    }

    /**
     * @return iterable<string, array{0: string, 1: array<string, mixed>, 2: string}>
     */
    public static function authRequests(): iterable
    {
        yield 'email-codes' => ['/api/v1/auth/email-codes', ['email' => 'user@example.com'], 'invalid_email'];
        yield 'sessions' => ['/api/v1/auth/sessions', ['email' => 'user@example.com', 'code' => '123456'], 'invalid_input'];
    }

    /**
     * @return iterable<string, array{0: string}>
     */
    public static function requestSchemas(): iterable
    {
        yield 'email-codes' => ['/api/v1/auth/email-codes'];
        yield 'sessions' => ['/api/v1/auth/sessions'];
    }

    /**
     * @return array<string, mixed>
     */
    private function requestBodySchema(string $route): array
    {
        $document = Yaml::parseFile(dirname(__DIR__, 2).'/openapi/eventhub.yaml');
        Assert::assertIsArray($document);

        $schema = $document['paths'][$route]['post']['requestBody']['content']['application/json']['schema'] ?? null;
        Assert::assertIsArray($schema, sprintf('Request body schema is missing for %s.', $route));

        if (isset($schema['$ref'])) {
            $name = substr((string) $schema['$ref'], strlen('#/components/schemas/'));
            $schema = $document['components']['schemas'][$name] ?? [];
        }

        return $schema;
    }

    private function responseMediaType(Response $response): string
    {
        return strtolower(trim(explode(';', (string) $response->headers->get('Content-Type'))[0]));
    }
}
