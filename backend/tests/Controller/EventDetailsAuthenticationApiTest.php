<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Tests\Contract\ApiAssertions;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

#[TestDox('Необязательная Bearer-аутентификация деталей события')]
final class EventDetailsAuthenticationApiTest extends WebTestCase
{
    use ApiAssertions;

    #[DataProvider('credentials')]
    #[TestDox('Детали проверяют предъявленную сессию до поиска события, а каталог игнорирует Bearer')]
    public function testOptionalSession(string $credential, string $method): void
    {
        $client = self::createClient();
        $client->disableReboot();
        $db = self::getContainer()->get(Connection::class);
        $db->beginTransaction();
        try {
            $db->executeStatement("INSERT INTO event_content (source_id, title, description, starts_at, timezone, capacity, published)
                VALUES ('details-auth', 'Event', '', '2030-01-01T12:00:00Z', 'UTC', 1, true),
                    ('details-auth-hidden', 'Hidden', 'Private', '2030-01-01T12:00:00Z', 'UTC', 1, false)");
            $user = $db->fetchOne("INSERT INTO identity_user (id, normalized_email, roles)
                VALUES (gen_random_uuid(), 'details-auth@example.org', '[\"ROLE_PARTICIPANT\"]') RETURNING id");
            $token = bin2hex(random_bytes(32));
            if (in_array($credential, ['valid', 'expired', 'revoked'], true)) {
                $db->executeStatement("INSERT INTO identity_session (id, user_id, token_hash, expires_at)
                    VALUES (gen_random_uuid(), ?, ?, clock_timestamp() + interval '1 hour')", [$user, hash('sha256', $token)]);
                if ('expired' === $credential) {
                    $db->executeStatement("UPDATE identity_session SET expires_at = clock_timestamp() - interval '1 second' WHERE user_id = ?", [$user]);
                } elseif ('revoked' === $credential) {
                    $db->executeStatement('UPDATE identity_session SET revoked_at = clock_timestamp() WHERE user_id = ?', [$user]);
                }
            }
            $headers = ['HTTP_AUTHORIZATION' => 'guest' === $credential ? '' : 'Bearer '.$token];
            $rejected = in_array($credential, ['invalid', 'expired', 'revoked'], true);
            foreach (['ru', 'en'] as $locale) {
                foreach (['details-auth' => 200, 'details-auth-missing' => 404, 'details-auth-hidden' => 200] as $id => $status) {
                    $client->request($method, '/api/v1/'.$locale.'/events/'.$id, server: $headers);
                    self::assertResponseStatusCodeSame($rejected ? 401 : $status);
                    $response = $client->getResponse();
                    self::assertTrue($response->headers->hasCacheControlDirective('private'));
                    self::assertTrue($response->headers->hasCacheControlDirective('no-store'));
                    self::assertFalse($response->headers->hasCacheControlDirective('public'));
                    self::assertFalse($response->headers->has('Set-Cookie'));
                    if ($rejected) {
                        self::assertSame('Bearer', $response->headers->get('WWW-Authenticate'));
                    } else {
                        self::assertFalse($response->headers->has('WWW-Authenticate'));
                    }
                    if ('HEAD' === $method) {
                        self::assertSame('', $response->getContent());
                    } elseif ($rejected) {
                        $this->assertJsonResponse($response, 401, 'ErrorResponse');
                        $body = json_decode($response->getContent(), false, flags: JSON_THROW_ON_ERROR);
                        self::assertSame('unauthorized', $body->error->code);
                        self::assertSame('Требуется действующая сессия.', $body->error->message);
                        self::assertEquals(new \stdClass(), $body->error->details);
                        self::assertNotEmpty($body->error->requestId);
                    } elseif ('details-auth-hidden' === $id) {
                        $this->assertJsonResponse($response, 200, 'EventUnpublished');
                        self::assertSame(['schemaVersion' => 1, 'status' => 'unpublished'], json_decode($response->getContent(), true, flags: JSON_THROW_ON_ERROR));
                    } elseif (200 === $status) {
                        $this->assertJsonResponse($response, 200, 'EventResponse');
                        $body = json_decode($response->getContent(), true, flags: JSON_THROW_ON_ERROR);
                        self::assertSame('details-auth', $body['event']['sourceId']);
                    } else {
                        self::assertJsonStringEqualsJsonString('{"error":"event_not_found"}', $response->getContent());
                    }
                }

                $client->request($method, '/api/v1/'.$locale.'/events', server: $headers);
                self::assertResponseStatusCodeSame(200);
                self::assertTrue($client->getResponse()->headers->hasCacheControlDirective('no-store'));
                self::assertFalse($client->getResponse()->headers->has('WWW-Authenticate'));
                if ('HEAD' === $method) {
                    self::assertSame('', $client->getResponse()->getContent());
                } else {
                    $body = json_decode($client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
                    self::assertNotContains('details-auth-hidden', array_column($body['items'], 'sourceId'));
                }
            }
        } finally {
            $db->rollBack();
        }
    }

    public static function credentials(): iterable
    {
        foreach (['guest', 'valid', 'invalid', 'expired', 'revoked'] as $credential) {
            foreach (['GET', 'HEAD'] as $method) {
                yield $credential.' '.$method => [$credential, $method];
            }
        }
    }
}
