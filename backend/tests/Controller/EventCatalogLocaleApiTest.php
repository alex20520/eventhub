<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

#[TestDox('Локаль каталога и деталей применяется к каждому полю отдельно')]
final class EventCatalogLocaleApiTest extends WebTestCase
{
    #[TestDox('Локаль применяется к каждому полю с подстановкой русского текста без изменения titleEn и descriptionEn')]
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
            $db->executeStatement("INSERT INTO event_translation (event_id, locale, title, description) VALUES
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
            foreach (['' => $ru, '?locale=ru' => $ru, '?locale=en' => $en] as $query => $expected) {
                $client->request('GET', '/api/v1/events'.$query);
                self::assertResponseStatusCodeSame(200);
                $body = json_decode($client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
                $items = [];
                foreach ($body['items'] as $item) {
                    $items[$item['sourceId']] = [$item['title'], $item['description']];
                }
                self::assertSame($expected, $items);

                foreach ($expected as $id => $text) {
                    $client->request('GET', '/api/v1/events/'.$id.$query);
                    self::assertResponseStatusCodeSame(200);
                    $details = json_decode($client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR)['event'];
                    self::assertSame($text, [$details['title'], $details['description']]);
                    $translations = match ($id) {
                        'locale-partial' => ['English title', null],
                        'locale-empty' => ['', ''],
                        default => [null, null],
                    };
                    self::assertSame($translations, [$details['titleEn'], $details['descriptionEn']]);
                }
            }
        } finally {
            $db->rollBack();
        }
    }

    #[DataProvider('invalidLocales')]
    #[TestDox('Неподдерживаемая или некорректная локаль возвращает 422 в каталоге и деталях')]
    public function testInvalidLocale(string $query): void
    {
        $client = self::createClient();
        $client->disableReboot();
        foreach (['/api/v1/events', '/api/v1/events/unknown-catalog-locale'] as $path) {
            $client->request('GET', $path.'?'.$query);
            self::assertResponseStatusCodeSame(422);
            $body = json_decode($client->getResponse()->getContent(), false, 512, JSON_THROW_ON_ERROR);
            self::assertSame('invalid_event_query', $body->error->code);
            self::assertIsString($body->error->message);
            self::assertIsObject($body->error->details);
            self::assertIsString($body->error->requestId);
        }
    }

    public static function invalidLocales(): iterable
    {
        yield 'unsupported' => ['locale=de'];
        yield 'case sensitive' => ['locale=EN'];
        yield 'empty' => ['locale='];
        yield 'array' => ['locale%5B%5D=en'];
    }
}
