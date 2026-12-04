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
            $this->seedSeat($eventId, "first-$id@example.test", $user);
            $this->seedSeat($eventId, "held-$id@example.test", $user, [
                'status' => 'pending_payment', 'holdExpiresAt' => date(DATE_ATOM, time() + 900),
            ]);
            foreach ([[1, 'synced', true], [3, 'sync_conflict', true], [3, 'synced', false]] as [$capacity, $syncStatus, $conflict]) {
                $this->db->update('event_content', ['capacity' => $capacity, 'sync_status' => $syncStatus], ['source_id' => $eventId]);
                $item = $read('organizer/events?page_size=1', 200)['items'][0];
                self::assertSame($conflict ? ['code' => 'capacity_conflict', 'capacity' => $capacity, 'occupiedSeats' => 2] : null, $item['warning']);
                self::assertSame($conflict ? 0 : 1, $item['availability']['availableSeats']);
                self::assertSame(2, $this->countSeats($eventId));
            }
            $far = $read('organizer/events?page=2147483647', 200);
            self::assertSame([], $far['items']);
            self::assertSame(2, $far['pagination']['totalItems']);
            foreach (['page[]=1', 'page=2147483648', 'page_size=0', 'locale=de'] as $query) {
                self::assertSame('invalid_management_query', $read('organizer/events?'.$query, 422)['error']['code']);
            }
            $this->db->update('identity_user', ['roles' => '["ROLE_ADMIN"]'], ['id' => $user]);
            $read('organizer/events', 403);
            self::assertGreaterThanOrEqual(3, $read('admin/events', 200)['pagination']['totalItems']);
        } finally {
            $this->db->rollBack();
        }
    }
}
