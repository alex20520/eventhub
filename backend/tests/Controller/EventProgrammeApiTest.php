<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

#[TestDox('Локализация программы события')]
final class EventProgrammeApiTest extends WebTestCase
{
    #[DataProvider('programmes')]
    #[TestDox('Программа выбирается по локали с подстановкой русского текста при отсутствии перевода')]
    public function testProgramme(string $localeQuery, ?string $ru, ?string $en, ?string $expected): void
    {
        $client = self::createClient();
        $db = self::getContainer()->get(Connection::class);
        $db->beginTransaction();
        try {
            $db->executeStatement("INSERT INTO event_content (source_id, title, description, starts_at, timezone, capacity, published)
                VALUES ('programme-test', 'Event', '', '2030-01-01T12:00:00Z', 'UTC', 1, true)");
            $db->executeStatement("INSERT INTO event_translation (event_id, locale, programme)
                VALUES ('programme-test', 'ru', ?), ('programme-test', 'en', ?)", [$ru, $en]);
            $client->request('GET', '/api/v1/events/programme-test'.$localeQuery);
            self::assertResponseStatusCodeSame(200);
            $event = json_decode($client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR)['event'];
            self::assertArrayHasKey('programme', $event);
            self::assertSame($expected, $event['programme']);
        } finally {
            $db->rollBack();
        }
    }

    public static function programmes(): iterable
    {
        yield 'Russian default' => ['', 'Русская программа', 'English programme', 'Русская программа'];
        yield 'English translation' => ['?locale=en', 'Русская программа', 'English programme', 'English programme'];
        yield 'fallback' => ['?locale=en', 'Русская программа', null, 'Русская программа'];
        yield 'empty translation' => ['?locale=en', 'Русская программа', '', ''];
        yield 'both absent' => ['?locale=en', null, null, null];
    }
}
