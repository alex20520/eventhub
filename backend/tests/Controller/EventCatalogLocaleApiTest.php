<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Exception\ResourceNotFoundException;

#[TestDox('Локаль каталога и деталей применяется к каждому полю отдельно')]
final class EventCatalogLocaleApiTest extends WebTestCase
{
    #[TestDox('Локаль применяется независимо по полям без публикации исходных переводов')]
    public function testLocalizedFieldsAndLegacyTranslations(): void
    {
        $client = self::createClient();
        $client->disableReboot();
        $db = self::getContainer()->get(Connection::class);
        $db->beginTransaction();
        try {
            $db->executeStatement('UPDATE event_content SET published = false WHERE published');
            foreach (['locale-partial', 'locale-empty', 'locale-absent'] as $id) {
                $db->executeStatement("INSERT INTO event_content (source_id, title, description, starts_at, timezone, capacity, published)
                    VALUES (?, 'Legacy title', 'Legacy description', '2030-01-01T12:00:00Z', 'UTC', 1, true)", [$id]);
            }
            $db->executeStatement("INSERT INTO event_translation (event_id, locale, title, summary) VALUES
                ('locale-partial', 'ru', 'Русское название', 'Русское описание'),
                ('locale-partial', 'en', 'English title', NULL),
                ('locale-empty', 'ru', 'Русское название', 'Русское описание'),
                ('locale-empty', 'en', '', ''),
                ('locale-absent', 'ru', 'Только русский', NULL)");

            $ru = [
                'locale-absent' => ['Только русский', ''],
                'locale-empty' => ['Русское название', 'Русское описание'],
                'locale-partial' => ['Русское название', 'Русское описание'],
            ];
            $en = [
                'locale-absent' => ['Только русский', ''],
                'locale-empty' => ['', ''],
                'locale-partial' => ['English title', 'Русское описание'],
            ];
            foreach (['ru' => $ru, 'en' => $en] as $locale => $expected) {
                $client->request('GET', '/api/v1/'.$locale.'/events');
                self::assertResponseStatusCodeSame(200);
                $body = json_decode($client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
                $items = [];
                foreach ($body['items'] as $item) {
                    $items[$item['sourceId']] = [$item['title'], $item['description']];
                }
                self::assertSame($expected, $items);

                foreach ($expected as $id => $text) {
                    $client->request('GET', '/api/v1/'.$locale.'/events/'.$id);
                    self::assertResponseStatusCodeSame(200);
                    $details = json_decode($client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR)['event'];
                    self::assertSame($text, [$details['title'], $details['description']]);
                    self::assertArrayNotHasKey('titleEn', $details);
                    self::assertArrayNotHasKey('descriptionEn', $details);
                }
            }

            // Query locale is no longer an API parameter and must not override the path.
            $client->request('GET', '/api/v1/ru/events?locale=en');
            self::assertResponseStatusCodeSame(200);
            $body = json_decode($client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
            $items = [];
            foreach ($body['items'] as $item) {
                $items[$item['sourceId']] = [$item['title'], $item['description']];
            }
            self::assertSame($ru, $items);
            $client->request('GET', '/api/v1/en/events/locale-partial?locale=ru');
            self::assertResponseStatusCodeSame(200);
            $details = json_decode($client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR)['event'];
            self::assertSame($en['locale-partial'], [$details['title'], $details['description']]);
        } finally {
            $db->rollBack();
        }
    }

    #[DataProvider('unsupportedLocales')]
    #[TestDox('Неподдерживаемая локаль в пути не маршрутизируется и возвращает 404')]
    public function testUnsupportedPathLocaleIsNotRouted(string $locale): void
    {
        $client = self::createClient();
        $client->catchExceptions(false);
        foreach (['/api/v1/'.$locale.'/events', '/api/v1/'.$locale.'/events/unknown-catalog-locale'] as $path) {
            $this->assertNotRouted($client, $path);
        }
    }

    #[TestDox('Отсутствующая локаль в пути не маршрутизируется')]
    public function testMissingPathLocaleIsNotRouted(): void
    {
        $client = self::createClient();
        $client->catchExceptions(false);
        foreach (['/api/v1/events', '/api/v1/events/unknown-catalog-locale'] as $path) {
            $this->assertNotRouted($client, $path);
        }
    }

    /**
     * An unmapped path must fail routing before the kernel renders and logs an error response.
     */
    private function assertNotRouted(KernelBrowser $client, string $path): void
    {
        try {
            $client->request('GET', $path);
        } catch (NotFoundHttpException $exception) {
            self::assertSame(404, $exception->getStatusCode(), $path);
            self::assertInstanceOf(ResourceNotFoundException::class, $exception->getPrevious(), $path);

            return;
        }

        self::fail(sprintf('Expected an unmapped route for %s.', $path));
    }

    public static function unsupportedLocales(): iterable
    {
        yield 'unsupported' => ['de'];
        yield 'case sensitive' => ['EN'];
        yield 'array-like segment' => ['ru%5B%5D'];
    }
}
