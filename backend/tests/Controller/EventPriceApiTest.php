<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

#[TestDox('Точное представление цены в каталоге и деталях события')]
final class EventPriceApiTest extends WebTestCase
{
    #[DataProvider('prices')]
    #[TestDox('Каталог и детали возвращают одинаковые цену и валюту без потери точности')]
    public function testDetailsAndCatalogUseTheSameExactPrice(?int $amount, int|string $expected, ?string $currency): void
    {
        $client = self::createClient();
        $client->disableReboot();
        $db = self::getContainer()->get(Connection::class);
        $db->beginTransaction();
        try {
            $db->insert('event_content', [
                'source_id' => 'details-price-test', 'title' => 'Event', 'description' => '',
                'starts_at' => '2030-01-01T12:00:00Z', 'timezone' => 'UTC', 'capacity' => 1,
                'published' => 'true', 'city_code' => 'details-price-test',
                'price_amount_minor' => $amount, 'price_currency' => $currency,
            ]);
            foreach (['/api/v1/ru/events/details-price-test', '/api/v1/ru/events?city=details-price-test'] as $path) {
                $client->request('GET', $path);
                self::assertResponseStatusCodeSame(200);
                $body = json_decode($client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
                $event = $body['event'] ?? $body['items'][0];
                self::assertSame('details-price-test', $event['sourceId']);
                self::assertArrayHasKey('amountMinor', $event);
                self::assertArrayHasKey('currency', $event);
                self::assertSame($expected, $event['amountMinor']);
                self::assertSame($currency, $event['currency']);
            }
        } finally {
            $db->rollBack();
        }
    }

    public static function prices(): iterable
    {
        yield 'unset' => [null, 0, null];
        yield 'zero' => [0, 0, null];
        yield 'paid' => [1999, 1999, 'RUB'];
        yield 'largest safe integer' => [9007199254740991, 9007199254740991, 'RUB'];
        yield 'first decimal string' => [9007199254740992, '9007199254740992', 'RUB'];
        yield 'bigint maximum' => [9223372036854775807, '9223372036854775807', 'RUB'];
    }
}
