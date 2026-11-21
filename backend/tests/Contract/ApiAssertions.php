<?php

declare(strict_types=1);

namespace App\Tests\Contract;

use Opis\JsonSchema\CompliantValidator;
use Opis\JsonSchema\Errors\ErrorFormatter;
use PHPUnit\Framework\Assert;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Yaml\Yaml;

trait ApiAssertions
{
    protected function assertJsonResponse(Response $response, int $status, string $schema): void
    {
        Assert::assertSame($status, $response->getStatusCode(), 'Unexpected HTTP status');
        Assert::assertSame('application/json', $this->responseMediaType($response), 'Unexpected response Content-Type');

        $document = Yaml::parseFile(dirname(__DIR__, 2).'/openapi/eventhub.yaml');
        Assert::assertSame('3.2.0', $document['openapi'] ?? null);
        // Opis checks a JSON Schema fragment, not the whole OpenAPI document.
        // Keep the original document in memory so its local $ref targets remain available.
        $document['$schema'] = 'https://json-schema.org/draft/2020-12/schema';
        $document['$ref'] = '#/components/schemas/'.$schema;
        $schemaDocument = json_decode(json_encode($document, JSON_THROW_ON_ERROR), false, 512, JSON_THROW_ON_ERROR);
        $body = $response->getContent();
        Assert::assertIsString($body);
        // Preserve JSON objects, including {}, instead of converting them to PHP arrays.
        $payload = json_decode($body, false, 512, JSON_THROW_ON_ERROR);
        $result = (new CompliantValidator())->validate($payload, $schemaDocument);
        $errors = $result->isValid() ? [] : (new ErrorFormatter())->format($result->error());

        Assert::assertTrue($result->isValid(), 'JSON violates '.$schema.': '.json_encode($errors, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
    }

    private function responseMediaType(Response $response): string
    {
        return strtolower(trim(explode(';', $response->headers->get('Content-Type', ''))[0]));
    }
}
