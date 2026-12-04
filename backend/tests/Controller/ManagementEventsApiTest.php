<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Tests\Registration\RegistrationFixtures;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class ManagementEventsApiTest extends WebTestCase
{
    use RegistrationFixtures;

    public function testOrganizerSourceIsOptionalAndUnique(): void
    {
        self::bootKernel();
        $this->db = self::getContainer()->get(Connection::class);
        $this->db->beginTransaction();
        try {
            $source = bin2hex(random_bytes(6));
            $first = $this->seedUser("first-$source@example.test");
            $second = $this->seedUser("second-$source@example.test");
            self::assertNull($this->db->fetchOne('SELECT organizer_source_id FROM identity_user WHERE id = ?', [$first]));
            $this->db->update('identity_user', ['organizer_source_id' => $source], ['id' => $first]);
            $this->expectException(\Doctrine\DBAL\Exception\UniqueConstraintViolationException::class);
            $this->db->update('identity_user', ['organizer_source_id' => $source], ['id' => $second]);
        } finally {
            $this->db->rollBack();
        }
    }

    public function testListsUseCurrentRolesAndAssignmentsBeforePagination(): void
    {
        $client = self::createClient();
        $client->disableReboot();
        $this->db = self::getContainer()->get(Connection::class);
        $this->db->beginTransaction();
        try {
            $id = bin2hex(random_bytes(6));
            $user = $this->seedUser("$id@example.test");
            $role = '["ROLE_ORGANIZER"]';
            $this->db->executeStatement('UPDATE identity_user SET roles = ? WHERE id = ?', [$role, $user]);
            $this->db->executeStatement("INSERT INTO identity_session (id, user_id, token_hash, expires_at) VALUES (gen_random_uuid(), ?, ?, now() + interval '1 hour')", [$user, hash('sha256', $id)]);
            foreach (['b', 'a', 'other'] as $suffix) {
                $this->seedEvent($id.$suffix, ['startsAt' => '2020-01-01', 'published' => false]);
                $this->db->insert('organizer_assignment', ['event_id' => $id.$suffix, 'organizer_source_id' => 'other' === $suffix ? $id.'other' : $id]);
            }
            $read = function (string $url, int $status) use ($client): array {
                $client->request('GET', '/api/v1/'.$url);
                self::assertResponseStatusCodeSame($status);
                self::assertTrue($client->getResponse()->headers->hasCacheControlDirective('no-store'));
                return json_decode($client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
            };
            $read('organizer/events', 401);
            $client->setServerParameter('HTTP_AUTHORIZATION', 'Bearer invalid');
            $read('organizer/events', 401);
            $read('admin/events', 401);
            $client->setServerParameter('HTTP_AUTHORIZATION', 'Bearer '.$id);
            self::assertSame([], $read('organizer/events', 200)['items']);
            $read('admin/events', 403);
            $this->db->update('identity_user', ['organizer_source_id' => $id], ['id' => $user]);
            $page = $read('organizer/events?page_size=1&locale=en', 200);
            self::assertSame(['page' => 1, 'pageSize' => 1, 'totalItems' => 2], $page['pagination']);
            self::assertSame($id.'a', $page['items'][0]['eventId']);
            self::assertFalse($page['items'][0]['published']);
            self::assertSame($id.'b', $read('organizer/events?page_size=1&page=2', 200)['items'][0]['eventId']);
            $eventId = $id.'a';
            $firstSeat = $this->seedSeat($eventId, "first-$id@example.test", $user);
            $secondSeat = $this->seedSeat($eventId, "held-$id@example.test", $user, [
                'groupId' => $this->db->fetchOne('SELECT group_id FROM registration WHERE id = ?', [$firstSeat]),
                'status' => 'pending_payment', 'holdExpiresAt' => date(DATE_ATOM, time() + 900),
            ]);
            foreach ([[1, 'synced', true], [3, 'sync_conflict', true], [3, 'synced', false]] as [$capacity, $syncStatus, $conflict]) {
                $this->db->update('event_content', ['capacity' => $capacity, 'sync_status' => $syncStatus], ['source_id' => $eventId]);
                $item = $read('organizer/events?page_size=1', 200)['items'][0];
                self::assertSame(2, $item['occupiedSeats']);
                self::assertSame($conflict ? ['code' => 'capacity_conflict', 'capacity' => $capacity, 'occupiedSeats' => 2] : null, $item['warning']);
                self::assertSame($conflict ? 0 : 1, $item['availability']['availableSeats']);
                self::assertSame(2, $this->countSeats($eventId));
            }
            $participants = "organizer/events/$eventId/participants";
            $client->setServerParameter('HTTP_X_ROLE', 'ROLE_ADMIN');
            $read("admin/events/$eventId/participants?role=admin", 403);
            $read("admin/events/$eventId/participants", 403);
            $default = $read($participants, 200);
            self::assertSame(1, $default['pagination']['totalItems']);
            self::assertSame("first-$id@example.test", $default['items'][0]['participantEmail']);
            self::assertNull($default['items'][0]['actions']['cancel']);
            self::assertSame(2, $default['event']['occupiedSeats']);
            foreach (['status[]=confirmed', 'status=', 'status=all,expired', 'status=unknown', 'status=confirmed,'] as $invalid) {
                self::assertSame('invalid_management_query', $read("$participants?$invalid", 422)['error']['code']);
            }
            $pending = $read("$participants?status=pending_payment,pending_payment", 200)['items'][0];
            self::assertSame($secondSeat, $pending['registrationId']);
            self::assertNotNull($pending['holdExpiresAt']);
            $read("organizer/events/unknown-$id/participants", 404);
            $read("organizer/events/{$id}other/participants", 403);
            $this->db->executeStatement("UPDATE registration SET hold_created_at = now() - interval '20 minutes', hold_expires_at = date_trunc('second', now()) WHERE event_id = ? AND status = 'pending_payment'", [$eventId]);
            self::assertSame('expired', $read("$participants?status=expired", 200)['items'][0]['status']);
            self::assertSame(1, $this->countSeats($eventId, 'pending_payment'));
            $this->db->executeStatement("UPDATE registration SET created_at = now(), price_amount_minor = 9007199254740993, price_currency = 'RUB' WHERE event_id = ?", [$eventId]);
            $firstPage = $read("$participants?status=all&page_size=1", 200)['items'][0];
            $secondPage = $read("$participants?status=all&page_size=1&page=2", 200)['items'][0];
            $expected = [$firstSeat, $secondSeat];
            sort($expected);
            self::assertSame($expected, [$firstPage['registrationId'], $secondPage['registrationId']]);
            self::assertSame($firstPage['groupId'], $secondPage['groupId']);
            self::assertSame('9007199254740993', $secondPage['amountMinor']);
            $this->db->update('organizer_assignment', ['organizer_source_id' => $id.'other'], ['event_id' => $eventId]);
            $read($participants, 403);
            $this->db->update('organizer_assignment', ['organizer_source_id' => $id], ['event_id' => $eventId]);
            $farSeats = $read("$participants?status=all&page=5", 200);
            self::assertSame([], $farSeats['items']);
            self::assertSame(2, $farSeats['pagination']['totalItems']);
            $far = $read('organizer/events?page=2147483647', 200);
            self::assertSame([], $far['items']);
            self::assertSame(2, $far['pagination']['totalItems']);
            foreach (['page[]=1', 'page=2147483648', 'page_size=0', 'locale=de'] as $query) {
                self::assertSame('invalid_management_query', $read('organizer/events?'.$query, 422)['error']['code']);
            }
            $this->db->update('identity_user', ['roles' => '["ROLE_ADMIN"]'], ['id' => $user]);
            $read('organizer/events', 403);
            $read($participants, 403);
            self::assertGreaterThanOrEqual(3, $read('admin/events', 200)['pagination']['totalItems']);
        } finally {
            $this->db->rollBack();
        }
    }
}
