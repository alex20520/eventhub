<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

#[TestDox('Публичные параметры каталога в OpenAPI')]
final class EventQueryContractApiTest extends WebTestCase
{
    #[TestDox('OpenAPI содержит только публичные параметры каталога и точные ограничения пагинации')]
    public function testQueryContractContainsOnlyPublicParameters(): void
    {
        $client = self::createClient();
        $client->request('GET', '/api/doc.json');
        self::assertResponseIsSuccessful();
        $document = json_decode($client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
        $parameters = $document['paths']['/api/v1/{locale}/events']['get']['parameters'];
        self::assertEqualsCanonicalizing(
            ['page', 'page_size', 'city', 'topic', 'date_from', 'date_to', 'query', 'available_only'],
            array_column(array_filter($parameters, static fn (array $parameter): bool => 'query' === $parameter['in']), 'name'),
        );
        $pathParameters = array_column(array_filter($parameters, static fn (array $parameter): bool => 'path' === $parameter['in']), null, 'name');
        self::assertSame(['locale'], array_keys($pathParameters));
        self::assertSame(['ru', 'en'], $pathParameters['locale']['schema']['enum']);
        $properties = $document['components']['schemas']['EventCatalogInputDTO']['properties'];
        self::assertArrayNotHasKey('validFacets', $properties);
        self::assertArrayNotHasKey('validDates', $properties);
        self::assertArrayNotHasKey('locale', $properties);
        self::assertSame('boolean', $properties['available_only']['type']);
        self::assertSame([true, false], $properties['available_only']['enum']);
        $parameters = array_column($parameters, null, 'name');
        self::assertSame('integer', $parameters['page_size']['schema']['type']);
        self::assertSame(20, $parameters['page_size']['schema']['default']);
        self::assertSame(1, $parameters['page_size']['schema']['minimum']);
        self::assertSame(2147483647, $parameters['page_size']['schema']['maximum']);
        $pagination = $document['components']['schemas']['EventCatalogPagination']['properties']['pageSize'];
        self::assertSame(1, $pagination['minimum']);
        self::assertSame(2147483647, $pagination['maximum']);
        self::assertArrayNotHasKey('enum', $pagination);
    }
}
