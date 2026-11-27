<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Event\ImportEvent;
use App\Event\Integration\Bitrix\BitrixEventSource;
use App\Event\SyncEvents;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

#[TestDox('Текстовый поиск по каталогу опубликованных событий')]
final class EventCatalogSearchApiTest extends WebTestCase
{
    #[TestDox('Поиск учитывает отображаемую локаль и обновления контента, игнорирует регистр и трактует % и _ буквально; query в виде массива возвращает 422')]
    public function testSearchUsesTheCurrentDisplayedLocaleAndTreatsSpecialCharactersLiterally(): void
    {
        $client = self::createClient();
        $client->disableReboot();
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $db = $em->getConnection();
        $db->beginTransaction();
        try {
            $this->import($em, [
                self::event('catalog-search-front', '2029-01-01', 'Фронтенд Форум', 'Тест EventHub', 'Frontend Forum', null),
                self::event('catalog-search-back', '2029-01-02', 'Бэкенд Форум', 'Тест EventHub', 'Backend Forum', 'Discount 10%_off'),
                self::event('catalog-search-design', '2029-01-03', 'Дизайн Форум', 'Тест EventHub', null, null, false),
            ]);
            foreach ([
                ['  фРОНТЕНД фОРУМ ', 'ru', ['catalog-search-front']],
                [' fRoNtEnD fORuM ', 'en', ['catalog-search-front']],
                ['форум', 'ru', ['catalog-search-front', 'catalog-search-back']],
                ['ТЕСТ EVENTHUB', 'en', ['catalog-search-front']],
                ['Бэкенд', 'en', []],
                ['10%_off', 'en', ['catalog-search-back']],
                ['%', 'en', ['catalog-search-back']],
                ['_', 'en', ['catalog-search-back']],
                ['   ', 'en', ['catalog-search-front', 'catalog-search-back']],
                ['Frontend  Forum', 'en', []],
                ['Дизайн', 'ru', []],
                ['body-only-needle', 'ru', []],
                ['body-only-needle', 'en', []],
            ] as [$query, $locale, $ids]) {
                self::assertResults($client, $query, $locale, $ids);
            }
            $client->request('GET', '/api/v1/events?query[]=forum');
            self::assertResponseStatusCodeSame(422);
            self::assertSame('invalid_event_query', json_decode($client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR)['error']['code']);

            $this->import($em, [self::event('catalog-search-front', '2029-01-01', 'Фронтенд Форум', '', 'Updated Conference', null, true, 2)]);
            self::assertResults($client, 'Frontend Forum', 'en', []);
            self::assertResults($client, 'updated conference', 'en', ['catalog-search-front']);
        } finally {
            $db->rollBack();
        }
    }

    private static function assertResults(KernelBrowser $client, string $query, string $locale, array $ids): void
    {
        $client->request('GET', '/api/v1/events?'.http_build_query(['query' => $query, 'locale' => $locale, 'city' => 'catalog-search']));
        self::assertResponseStatusCodeSame(200);
        $body = json_decode($client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame($ids, array_column($body['items'], 'sourceId'), $query);
        self::assertSame(count($ids), $body['pagination']['totalItems'], $query);
    }

    private static function event(string $id, string $date, string $title, string $description, ?string $titleEn, ?string $descriptionEn, bool $published = true, int $version = 1): array
    {
        return [
            'sourceId' => $id, 'sourceVersion' => $version, 'published' => $published,
            'startsAt' => $date.'T12:00:00+00:00', 'timezone' => 'UTC', 'capacity' => 10,
            'format' => 'online', 'cityCode' => 'catalog-search', 'topicCode' => 'it',
            'priceAmountMinor' => null, 'priceCurrency' => null, 'registrationOpensAt' => null,
            'organizerId' => null, 'coverImageUrl' => null, 'venue' => null, 'speakers' => [],
            'translations' => [
                'ru' => ['title' => $title, 'description' => $description, 'body' => 'body-only-needle', 'programme' => null],
                'en' => ['title' => $titleEn, 'description' => $descriptionEn, 'body' => 'body-only-needle', 'programme' => null],
            ],
        ];
    }

    private function import(EntityManagerInterface $em, array $items): void
    {
        $response = new MockResponse(json_encode(['schemaVersion' => 2, 'items' => $items], JSON_THROW_ON_ERROR));
        $source = new BitrixEventSource(new MockHttpClient($response), 'https://bitrix.example.test/events', 'integration-secret');
        (new SyncEvents($source, new ImportEvent($em), $em))->sync();
    }
}
