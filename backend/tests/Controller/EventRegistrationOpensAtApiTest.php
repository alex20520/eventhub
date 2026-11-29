<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

#[TestDox('Время открытия регистрации в API события')]
final class EventRegistrationOpensAtApiTest extends WebTestCase
{
    #[DataProvider('openingTimes')]
    #[TestDox('Поле registrationOpensAt присутствует в ответе, включая случай без настроенного времени')]
    public function testOpeningTimeIsPresentEvenWithoutConfiguration(?string $stored, ?string $expected): void
    {
        $client = self::createClient();
        $db = self::getContainer()->get(Connection::class);
        $db->beginTransaction();
        try {
            $db->insert('event_content', [
                'source_id' => 'event-registration-opening', 'title' => 'Event', 'description' => '',
                'starts_at' => '2099-08-01T12:00:00Z', 'timezone' => 'Asia/Kolkata', 'capacity' => 1,
                'published' => 'true', 'registration_opens_at' => $stored,
            ]);
            $client->request('GET', '/api/v1/ru/events/event-registration-opening');
            self::assertResponseStatusCodeSame(200);
            $event = json_decode($client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR)['event'];
            self::assertArrayHasKey('registrationOpensAt', $event);
            self::assertSame($expected, $event['registrationOpensAt']);
        } finally {
            $db->rollBack();
        }
    }

    public static function openingTimes(): iterable
    {
        yield 'set in event time zone' => ['2099-07-31T05:30:15Z', '2099-07-31T11:00:15+05:30'];
        yield 'unset' => [null, null];
    }
}
