<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

#[TestDox('Запрет кэширования ответов API деталей события')]
final class EventDetailsCacheApiTest extends WebTestCase
{
    #[DataProvider('responses')]
    #[TestDox('Гостевые и авторизованные ответы деталей содержат Cache-Control: private, no-store')]
    public function testDetailsAreNotStored(string $method, string $locale, string $suffix, int $status, bool $authenticated): void
    {
        $client = self::createClient();
        $db = self::getContainer()->get(Connection::class);
        $db->beginTransaction();
        try {
            $db->executeStatement("INSERT INTO event_content (source_id, title, description, starts_at, timezone, capacity, published)
                VALUES ('event-details-cache', 'Event', '', '2030-01-01T12:00:00Z', 'UTC', 1, true)");
            $token = bin2hex(random_bytes(32));
            if ($authenticated) {
                $user = $db->fetchOne("INSERT INTO identity_user (id, normalized_email, roles)
                    VALUES (gen_random_uuid(), 'details-cache@example.org', '[\"ROLE_PARTICIPANT\"]') RETURNING id");
                $db->executeStatement("INSERT INTO identity_session (id, user_id, token_hash, expires_at)
                    VALUES (gen_random_uuid(), ?, ?, clock_timestamp() + interval '1 hour')", [$user, hash('sha256', $token)]);
            }
            $client->request($method, '/api/v1/'.$locale.'/events/event-details-cache'.$suffix, server: ['HTTP_AUTHORIZATION' => $authenticated ? 'Bearer '.$token : '']);
            self::assertResponseStatusCodeSame($status);
            self::assertTrue($client->getResponse()->headers->hasCacheControlDirective('no-store'));
            self::assertTrue($client->getResponse()->headers->hasCacheControlDirective('private'));
            self::assertFalse($client->getResponse()->headers->hasCacheControlDirective('public'));
            if ('HEAD' === $method) {
                self::assertSame('', $client->getResponse()->getContent());
            }
        } finally {
            $db->rollBack();
        }
    }

    public static function responses(): iterable
    {
        foreach (['GET', 'HEAD'] as $method) {
            foreach (['ru', 'en'] as $locale) {
                foreach ([false, true] as $authenticated) {
                    $prefix = $method.' '.$locale.' '.($authenticated ? 'session' : 'guest');
                    yield $prefix.' details' => [$method, $locale, '', 200, $authenticated];
                    yield $prefix.' unknown' => [$method, $locale, '-missing', 404, $authenticated];
                }
            }
        }
    }
}
