<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Identity\Participant;
use App\Registration\Repository\SeatLedger;
use App\Tests\Contract\ApiAssertions;
use Doctrine\DBAL\Connection;
use Opis\JsonSchema\CompliantValidator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Yaml\Yaml;

#[TestDox('Доступ к снятому событию по собственному действующему месту')]
final class EventUnpublishedAccessApiTest extends WebTestCase
{
    use ApiAssertions;

    #[DataProvider('visitors')]
    #[TestDox('После снятия тот же URL возвращает только нейтральное состояние, а каталог исключает событие')]
    public function testUnpublishedEvent(string $locale, string $method, bool $authenticated): void
    {
        $client = self::createClient();
        $client->disableReboot();
        $db = self::getContainer()->get(Connection::class);
        $db->beginTransaction();
        try {
            $id = 'unpublished-'.bin2hex(random_bytes(8));
            $db->executeStatement("INSERT INTO event_content (source_id, title, description, starts_at, timezone, capacity, published)
                VALUES (?, ?, 'Private description', '2030-01-01T12:00:00Z', 'UTC', 10, true)", [$id, $id]);
            $headers = ['HTTP_AUTHORIZATION' => ''];
            if ($authenticated) {
                $user = $db->fetchOne("INSERT INTO identity_user (id, normalized_email, roles)
                    VALUES (gen_random_uuid(), ?, '[\"ROLE_PARTICIPANT\"]') RETURNING id", [$id.'@example.org']);
                $token = bin2hex(random_bytes(32));
                $db->executeStatement("INSERT INTO identity_session (id, user_id, token_hash, expires_at)
                    VALUES (gen_random_uuid(), ?, ?, clock_timestamp() + interval '1 hour')", [$user, hash('sha256', $token)]);
                $headers['HTTP_AUTHORIZATION'] = 'Bearer '.$token;
            }
            $url = '/api/v1/'.$locale.'/events/'.$id;
            $catalogUrl = '/api/v1/'.$locale.'/events?query='.$id;
            $client->request('GET', $url, server: $headers);
            $this->assertJsonResponse($client->getResponse(), 200, 'EventResponse');
            $published = json_decode($client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
            self::assertSame($id, $published['event']['sourceId']);
            self::assertArrayNotHasKey('status', $published);
            $client->request('GET', $catalogUrl, server: $headers);
            self::assertResponseStatusCodeSame(200);
            $catalog = json_decode($client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
            self::assertSame([$id], array_column($catalog['items'], 'sourceId'));
            self::assertSame(1, $catalog['pagination']['totalItems']);

            $db->executeStatement('UPDATE event_content SET published = false WHERE source_id = ?', [$id]);
            $client->request($method, $url, server: $headers);
            self::assertResponseStatusCodeSame(200);
            self::assertSame('no-store, private', $client->getResponse()->headers->get('Cache-Control'));
            self::assertFalse($client->getResponse()->headers->has('Set-Cookie'));
            self::assertFalse($client->getResponse()->headers->has('WWW-Authenticate'));
            if ('HEAD' === $method) {
                self::assertSame('', $client->getResponse()->getContent());
            } else {
                $this->assertJsonResponse($client->getResponse(), 200, 'EventUnpublished');
                self::assertSame(['schemaVersion' => 1, 'status' => 'unpublished'], json_decode($client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR));
            }

            $client->request('GET', $catalogUrl, server: $headers);
            $this->assertJsonResponse($client->getResponse(), 200, 'EventCatalogResponse');
            self::assertTrue($client->getResponse()->headers->hasCacheControlDirective('no-store'));
            $catalog = json_decode($client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
            self::assertSame([], $catalog['items']);
            self::assertSame(0, $catalog['pagination']['totalItems']);

            $client->request($method, $url.'-missing', server: $headers);
            self::assertResponseStatusCodeSame(404);
            self::assertSame('no-store, private', $client->getResponse()->headers->get('Cache-Control'));
            if ('HEAD' === $method) {
                self::assertSame('', $client->getResponse()->getContent());
            } else {
                $this->assertJsonResponse($client->getResponse(), 404, 'LegacyEventNotFound');
                self::assertSame(['error' => 'event_not_found'], json_decode($client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR));
            }
        } finally {
            $db->rollBack();
        }
    }

    public static function visitors(): iterable
    {
        foreach (['ru', 'en'] as $locale) {
            foreach (['GET', 'HEAD'] as $method) {
                foreach ([false, true] as $authenticated) {
                    yield $locale.' '.$method.' '.($authenticated ? 'unrelated user' : 'guest') => [$locale, $method, $authenticated];
                }
            }
        }
    }

    #[DataProvider('seatAccessCases')]
    #[TestDox('Один URL проверяет собственное место, статус и срок; роль и авторство не расширяют доступ')]
    public function testSeatAccess(string $locale, string $method, string $scenario, bool $allowed): void
    {
        $client = self::createClient();
        $client->disableReboot();
        $db = self::getContainer()->get(Connection::class);
        $db->beginTransaction();
        try {
            $id = 'seat-access-'.bin2hex(random_bytes(8));
            $db->executeStatement("INSERT INTO event_content (source_id, title, description, starts_at, timezone, capacity, published)
                VALUES (?, 'Private event', 'Private description', '2030-01-01T12:00:00Z', 'UTC', 10, false)", [$id]);
            $db->executeStatement("INSERT INTO event_translation (event_id, locale, title, description)
                VALUES (?, 'en', 'Private English title', 'Private English description')", [$id]);
            $email = $id.'@example.org';
            $user = $this->user($db, $email, '["ROLE_ADMIN", "ROLE_ORGANIZER"]');
            $author = $this->user($db, 'author-'.$email);
            $other = $this->user($db, 'other-'.$email);
            $token = bin2hex(random_bytes(32));
            $db->executeStatement("INSERT INTO identity_session (id, user_id, token_hash, expires_at)
                VALUES (gen_random_uuid(), ?, ?, clock_timestamp() + interval '1 hour')", [$user, hash('sha256', $token)]);
            $db->executeStatement('INSERT INTO organizer_assignment (event_id, organizer_source_id) VALUES (?, ?)', [$id, 'staff-'.$id]);
            $ownId = in_array($scenario, ['confirmed-id', 'confirmed-old-deadline', 'pending', 'deadline', 'expired-hold', 'cancelled', 'expired-status', 'other-eligible'], true);
            $ownEmail = in_array($scenario, ['confirmed-email', 'pending', 'deadline', 'expired-hold', 'cancelled', 'expired-status'], true);
            $status = match ($scenario) {
                'pending', 'deadline', 'expired-hold' => 'pending_payment',
                'cancelled', 'other-eligible' => 'cancelled',
                'expired-status' => 'expired',
                default => 'confirmed',
            };
            $deadline = match ($scenario) {
                'deadline' => "date_trunc('second', clock_timestamp())",
                'expired-hold', 'confirmed-old-deadline' => "clock_timestamp() - interval '1 hour'",
                default => "clock_timestamp() + interval '1 hour'",
            };
            $seatEvent = $id;
            if ('other-event' === $scenario) {
                $seatEvent .= '-other';
                $db->executeStatement("INSERT INTO event_content (source_id, title, description, starts_at, timezone, capacity, published)
                    VALUES (?, 'Other event', '', '2030-01-01T12:00:00Z', 'UTC', 10, true)", [$seatEvent]);
                $ownId = $ownEmail = true;
            }
            if ('staff-only' !== $scenario) {
                $this->seat($db, $seatEvent, 'representative' === $scenario ? $user : $author,
                    $ownId ? $user : ('confirmed-email' === $scenario ? null : $other),
                    $ownEmail ? $email : 'someone-'.$email, $status, $deadline);
            }
            if ('other-eligible' === $scenario) {
                $this->seat($db, $id, $author, null, $email, 'confirmed');
            }
            $headers = ['HTTP_AUTHORIZATION' => 'Bearer '.$token];
            $url = '/api/v1/'.$locale.'/events/'.$id;
            // Идентификаторы и email запроса не участвуют в проверке права.
            $client->request($method, $url.'?participant_id='.$other.'&email=someone-'.$email, server: $headers);
            self::assertResponseStatusCodeSame(200);
            self::assertSame('no-store, private', $client->getResponse()->headers->get('Cache-Control'));
            if ('HEAD' === $method) {
                self::assertSame('', $client->getResponse()->getContent());
            } else {
                $this->assertJsonResponse($client->getResponse(), 200, $allowed ? 'EventResponse' : 'EventUnpublished');
                $body = json_decode($client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
                self::assertSame(1, $body['schemaVersion']);
                self::assertSame('unpublished', $body['status']);
                if ($allowed) {
                    self::assertSame($id, $body['event']['sourceId']);
                    self::assertSame('en' === $locale ? 'Private English title' : 'Private event', $body['event']['title']);
                    self::assertSame('en' === $locale ? 'Private English description' : 'Private description', $body['event']['body']);
                    self::assertFalse($body['event']['availability']['canRegister']);
                    self::assertSame('registration_closed', $body['event']['availability']['reason']);
                    self::assertArrayHasKey('programmeItems', $body['event']);
                } else {
                    self::assertSame(['schemaVersion' => 1, 'status' => 'unpublished'], $body);
                }
                $this->assertDisjointSuccessForms($body, $allowed);
            }
            $client->request('GET', '/api/v1/'.$locale.'/events?query='.$id, server: $headers);
            self::assertResponseStatusCodeSame(200);
            $catalog = json_decode($client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
            self::assertNotContains($id, array_column($catalog['items'], 'sourceId'));
            if ('expired-hold' === $scenario || 'deadline' === $scenario) {
                self::assertSame('pending_payment', $db->fetchOne('SELECT status FROM registration WHERE event_id = ?', [$id]));
            }
        } finally {
            $db->rollBack();
        }
    }

    public static function seatAccessCases(): iterable
    {
        foreach (['ru', 'en'] as $locale) {
            foreach (['GET', 'HEAD'] as $method) {
                foreach (['confirmed-id', 'confirmed-email', 'confirmed-old-deadline', 'pending', 'deadline', 'expired-hold', 'cancelled', 'expired-status', 'representative', 'staff-only', 'other-event', 'other-eligible'] as $scenario) {
                    yield "$locale $method $scenario" => [$locale, $method, $scenario, in_array($scenario, ['confirmed-id', 'confirmed-email', 'confirmed-old-deadline', 'pending', 'other-eligible'], true)];
                }
            }
        }
    }

    #[TestDox('Один URL даёт полные детали участнику и коллеге без participant_id, гостю и постороннему — только нейтральное тело')]
    public function testSameUrlForDifferentSessions(): void
    {
        $client = self::createClient();
        $client->disableReboot();
        $db = self::getContainer()->get(Connection::class);
        $db->beginTransaction();
        try {
            $id = 'same-url-'.bin2hex(random_bytes(8));
            $db->executeStatement("INSERT INTO event_content (source_id, title, description, starts_at, timezone, capacity, published)
                VALUES (?, 'Private event', 'Private description', '2030-01-01T12:00:00Z', 'UTC', 10, false)", [$id]);
            $credentials = ['guest' => ''];
            $outsider = $this->user($db, 'outsider-'.$id.'@example.org');
            foreach (['outsider', 'attendee', 'colleague'] as $visitor) {
                $email = $visitor.'-'.$id.'@example.org';
                $user = 'outsider' === $visitor ? $outsider : $this->user($db, $email);
                $token = bin2hex(random_bytes(32));
                $db->executeStatement("INSERT INTO identity_session (id, user_id, token_hash, expires_at)
                    VALUES (gen_random_uuid(), ?, ?, clock_timestamp() + interval '1 hour')", [$user, hash('sha256', $token)]);
                $credentials[$visitor] = 'Bearer '.$token;
                if ('outsider' !== $visitor) {
                    $this->seat($db, $id, $outsider, 'colleague' === $visitor ? null : $user, $email, 'confirmed');
                }
            }
            foreach (['ru', 'en'] as $locale) {
                $url = '/api/v1/'.$locale.'/events/'.$id;
                foreach (['guest', 'outsider', 'attendee', 'colleague', 'outsider', 'guest'] as $visitor) {
                    $client->request('GET', $url, server: ['HTTP_AUTHORIZATION' => $credentials[$visitor]]);
                    self::assertResponseStatusCodeSame(200);
                    self::assertSame('no-store, private', $client->getResponse()->headers->get('Cache-Control'));
                    $body = json_decode($client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
                    $full = in_array($visitor, ['attendee', 'colleague'], true);
                    self::assertSame($full, array_key_exists('event', $body));
                    self::assertSame('unpublished', $body['status']);
                    $this->assertDisjointSuccessForms($body, $full);
                    if ($full) {
                        self::assertSame($id, $body['event']['sourceId']);
                    } else {
                        self::assertSame(['schemaVersion' => 1, 'status' => 'unpublished'], $body);
                    }
                }
            }
        } finally {
            $db->rollBack();
        }
    }

    #[TestDox('Резерв даёт право за микросекунду до срока, но не ровно в срок и не после него')]
    public function testExactHoldBoundary(): void
    {
        self::bootKernel();
        $db = self::getContainer()->get(Connection::class);
        $db->beginTransaction();
        try {
            $id = 'seat-boundary-'.bin2hex(random_bytes(8));
            $db->executeStatement("INSERT INTO event_content (source_id, title, description, starts_at, timezone, capacity, published)
                VALUES (?, 'Private event', '', '2030-01-01T12:00:00Z', 'UTC', 10, false)", [$id]);
            $email = $id.'@example.org';
            $userId = $this->user($db, $email);
            $this->seat($db, $id, $userId, null, $email, 'pending_payment', "'2030-01-01T11:00:00Z'::timestamptz");
            $user = new Participant($userId, '  '.strtoupper($email).'  ', [], 'session', '2030-01-01T12:00:00Z');
            $seats = self::getContainer()->get(SeatLedger::class);
            $at = new \DateTimeImmutable('2030-01-01T11:00:00Z');
            self::assertTrue($seats->hasEligibleOwnSeat($id, $user, $at->modify('-1 microsecond')));
            self::assertFalse($seats->hasEligibleOwnSeat($id, $user, $at));
            self::assertFalse($seats->hasEligibleOwnSeat($id, $user, $at->modify('+1 microsecond')));
        } finally {
            $db->rollBack();
        }
    }

    private function user(Connection $db, string $email, string $roles = '["ROLE_PARTICIPANT"]'): string
    {
        return $db->fetchOne('INSERT INTO identity_user (id, normalized_email, roles) VALUES (gen_random_uuid(), ?, ?) RETURNING id', [$email, $roles]);
    }

    private function seat(Connection $db, string $eventId, string $author, ?string $participant, string $email, string $status, string $deadline = 'NULL'): void
    {
        $group = $db->fetchOne('INSERT INTO registration_group (id, event_id, created_by, registration_mode) VALUES (gen_random_uuid(), ?, ?, \'group\') RETURNING id', [$eventId, $author]);
        $db->executeStatement("INSERT INTO registration (id, event_id, group_id, created_by, participant_id, normalized_email,
            participant_email_snapshot, participant_name_snapshot, status, price_amount_minor, hold_expires_at)
            VALUES (gen_random_uuid(), ?, ?, ?, ?, ?, ?, 'Participant', ?, 0, $deadline)",
            [$eventId, $group, $author, $participant, $email, $email, $status]);
    }

    private function assertDisjointSuccessForms(array $body, bool $full): void
    {
        $document = Yaml::parseFile(dirname(__DIR__, 2).'/openapi/eventhub.yaml');
        $document['$schema'] = 'https://json-schema.org/draft/2020-12/schema';
        foreach (['EventResponse' => $full, 'EventUnpublished' => !$full] as $schema => $expected) {
            $document['$ref'] = '#/components/schemas/'.$schema;
            $result = (new CompliantValidator())->validate(
                json_decode(json_encode($body, JSON_THROW_ON_ERROR)),
                json_decode(json_encode($document, JSON_THROW_ON_ERROR)),
            );
            self::assertSame($expected, $result->isValid(), $schema.' must match exactly one success form');
        }
    }
}
