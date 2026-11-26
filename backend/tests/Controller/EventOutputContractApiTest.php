<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use Opis\JsonSchema\CompliantValidator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

#[TestDox('Контракт OpenAPI для доступности и цены события')]
final class EventOutputContractApiTest extends WebTestCase
{
    #[TestDox('Схема деталей требует объект availability и не допускает null')]
    public function testDetailsRequireNonNullAvailability(): void
    {
        $schemas = $this->schemas();
        self::assertContains('availability', $schemas['EventView']['required']);
        self::assertSame('#/components/schemas/EventAvailability', $schemas['EventView']['properties']['availability']['$ref']);
        self::assertArrayNotHasKey('anyOf', $schemas['EventView']['properties']['availability']);
        self::assertArrayNotHasKey('default', $schemas['EventView']['properties']['availability']);
    }

    #[DataProvider('prices')]
    #[TestDox('Схемы цены принимают безопасные целые числа и точные десятичные строки в диапазоне int64')]
    public function testEventPriceSchemasEnforceExactRepresentation(int|string $amount, bool $valid): void
    {
        $schemas = $this->schemas();
        foreach (['EventCatalogItem', 'EventView'] as $name) {
            $schema = json_decode(json_encode($schemas[$name]['properties']['amountMinor'], JSON_THROW_ON_ERROR), false, 512, JSON_THROW_ON_ERROR);
            $result = (new CompliantValidator())->validate($amount, $schema);
            self::assertSame($valid, $result->isValid(), $name.': '.json_encode($amount, JSON_THROW_ON_ERROR));
        }
    }

    public static function prices(): iterable
    {
        yield 'zero' => [0, true];
        yield 'safe maximum' => [9007199254740991, true];
        yield 'first string' => ['9007199254740992', true];
        yield '17 digits' => ['10000000000000000', true];
        yield '18 digits' => ['100000000000000000', true];
        yield 'int64 maximum' => ['9223372036854775807', true];
        yield 'small string' => ['5', false];
        yield 'leading zeroes' => ['0000000000000000', false];
        yield 'safe integer as string' => ['9007199254740991', false];
        yield 'below string range' => ['8999999999999999', false];
        yield 'above int64' => ['9223372036854775808', false];
        yield '19 nines' => ['9999999999999999999', false];
        yield 'trailing newline' => ["9007199254740992\n", false];
        yield 'unsafe number' => [9007199254740992, false];
    }

    private function schemas(): array
    {
        $client = self::createClient();
        $client->request('GET', '/api/doc.json');
        self::assertResponseIsSuccessful();

        return json_decode($client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR)['components']['schemas'];
    }
}
