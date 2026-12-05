<?php

declare(strict_types=1);

namespace App\Tests\Registration;

use App\Tests\Contract\ApiAssertions;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Проверки прав на команду отмены 2.3: участник, автор группы и администратор
 * проходят один и тот же сценарий, а роль организатора права не добавляет.
 */
#[TestDox('Права на отмену одного места через реальный Symfony HTTP kernel')]
final class CancellationAccessApiTest extends WebTestCase
{
    use RegistrationFixtures;
    use ApiAssertions;

    private KernelBrowser $client;
    private ?string $token = null;
    private string $currentUserId = '';
    private string $eventId = '';

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->client->disableReboot();
        $this->db = self::getContainer()->get(Connection::class);
        $this->db->beginTransaction();
        $this->eventId = 'cancel-access-'.bin2hex(random_bytes(5));
        $this->seedEvent($this->eventId);
        $this->client->setServerParameter('REMOTE_ADDR', '198.51.100.31');
        self::getContainer()->get('limiter.registrations_source')->create('198.51.100.31')->reset();
    }

    protected function tearDown(): void
    {
        if ($this->db->isTransactionActive()) {
            $this->db->rollBack();
        }
        parent::tearDown();
    }

    #[TestDox('Коллега отменяет своё место без привязки к аккаунту, но не соседнее чужое')]
    public function testColleagueCancelsOwnSeatOnly(): void
    {
        $author = $this->seedUser($this->email('author'));
        $group = $this->seedGroup($this->eventId, $author);
        $colleagueEmail = $this->email('colleague');
        $own = $this->seedSeat($this->eventId, $colleagueEmail, $author, ['groupId' => $group]);
        $neighbour = $this->seedSeat($this->eventId, $this->email('neighbour'), $author, ['groupId' => $group]);
        self::assertNull($this->db->fetchOne('SELECT participant_id FROM registration WHERE id = ?', [$own]));

        $this->authenticate($colleagueEmail);
        self::assertSame('cancelled', $this->cancel($own)['status']);
        self::assertSame($this->currentUserId, $this->snapshotActor($own), 'Исполнитель — подтверждённый email сессии.');

        $this->request('POST', '/api/v1/registrations/'.$neighbour.'/cancellation');
        $this->assertJsonResponse($this->client->getResponse(), 404, 'ErrorResponse');
        self::assertSame('registration_not_found', $this->body()['error']['code']);
        self::assertSame('confirmed', $this->seatRow($neighbour)['status'], 'Соседнее место не меняется.');
        self::assertSame(0, $this->snapshotCount($neighbour));
    }

    #[TestDox('Автор группы отменяет созданное место, не занимая в ней своего')]
    public function testGroupAuthorCancelsWithoutOwnSeat(): void
    {
        $authorEmail = $this->email('group-author');
        $author = $this->seedUser($authorEmail);
        $group = $this->seedGroup($this->eventId, $author);
        $seat = $this->seedSeat($this->eventId, $this->email('group-colleague'), $author, ['groupId' => $group]);
        self::assertSame(0, (int) $this->db->fetchOne(
            'SELECT count(*) FROM registration WHERE event_id = ? AND normalized_email = ?',
            [$this->eventId, $authorEmail],
        ), 'У автора нет собственного места.');

        $this->authenticate($authorEmail);
        self::assertSame('cancelled', $this->cancel($seat)['status']);
        self::assertSame($this->currentUserId, $this->snapshotActor($seat));
        self::assertSame(1, $this->historyCount($seat));
    }

    #[TestDox('Администратор отменяет чужое место тем же сценарием и от своего имени')]
    public function testAdministratorCancelsAnySeat(): void
    {
        $author = $this->seedUser($this->email('admin-target-author'));
        $seat = $this->seedSeat($this->eventId, $this->email('admin-target'), $author);

        $this->authenticate($this->email('admin'), ['ROLE_PARTICIPANT', 'ROLE_ADMIN']);
        $history = '/api/v1/admin/registrations/'.$seat.'/history';
        $this->request('GET', $history);
        $this->assertJsonResponse($this->client->getResponse(), 200, 'RegistrationHistoryPage');
        self::assertTrue($this->body()['registration']['actions']['cancel']['allowed']);
        self::assertSame('cancelled', $this->cancel($seat)['status']);
        self::assertSame($this->currentUserId, $this->snapshotActor($seat), 'Исполнитель — администратор из сессии.');
        self::assertSame(1, $this->snapshotCount($seat));
        self::assertSame(1, $this->historyCount($seat));
        $this->request('GET', $history);
        $this->assertJsonResponse($this->client->getResponse(), 200, 'RegistrationHistoryPage');
        $fact = $this->body()['timeline'][0];
        self::assertSame($this->currentUserId, $fact['actorId']);
        self::assertSame('cancelled', $fact['toStatus']);
        self::assertSame($this->body()['registration']['cancellation']['refundWindow'], $fact['reason']);
        $this->request('GET', $history.'?page=2&page_size=1');
        self::assertSame([], $this->body()['timeline']);
        self::assertSame(1, $this->body()['pagination']['totalItems']);
        $this->request('GET', '/api/v1/admin/registrations/unknown/history');
        self::assertResponseStatusCodeSame(404);
    }

    #[TestDox('История проверяет сессию, роль и существование места до параметров запроса')]
    public function testHistoryAccessPrecedesQueryValidation(): void
    {
        $author = $this->seedUser($this->email('history-order-author'));
        $seat = $this->seedSeat($this->eventId, $this->email('history-order-seat'), $author);
        $unknown = '00000000-0000-4000-8000-000000000099';
        foreach ([$seat, $unknown, 'unknown'] as $id) {
            $this->request('GET', '/api/v1/admin/registrations/'.$id.'/history?page=0');
            $this->assertJsonResponse($this->client->getResponse(), 401, 'ErrorResponse');
            self::assertSame('unauthorized', $this->body()['error']['code']);
        }
        $this->authenticate($this->email('history-order-participant'));
        foreach ([$seat, $unknown, 'unknown'] as $id) {
            $this->request('GET', '/api/v1/admin/registrations/'.$id.'/history?page=0');
            $this->assertJsonResponse($this->client->getResponse(), 403, 'ErrorResponse');
            self::assertSame('forbidden', $this->body()['error']['code']);
        }
        $this->authenticate($this->email('history-order-admin'), ['ROLE_ADMIN']);
        foreach ([$unknown, 'unknown'] as $id) {
            foreach (['', '?page=0', '?page_size=2147483648'] as $query) {
                $this->request('GET', '/api/v1/admin/registrations/'.$id.'/history'.$query);
                $this->assertJsonResponse($this->client->getResponse(), 404, 'ErrorResponse');
                self::assertSame('registration_not_found', $this->body()['error']['code']);
                self::assertTrue($this->client->getResponse()->headers->hasCacheControlDirective('no-store'));
            }
        }
        $this->request('GET', '/api/v1/admin/registrations/'.$seat.'/history?page=0');
        $this->assertJsonResponse($this->client->getResponse(), 422, 'ErrorResponse');
        self::assertSame('invalid_management_query', $this->body()['error']['code']);
    }

    #[TestDox('История принимает верхнюю границу page/page_size и отклоняет превышение')]
    public function testHistoryPaginationUpperBounds(): void
    {
        $author = $this->seedUser($this->email('history-bounds-author'));
        $seat = $this->seedSeat($this->eventId, $this->email('history-bounds-seat'), $author);
        $url = '/api/v1/admin/registrations/'.$seat.'/history';
        $this->authenticate($this->email('history-bounds-admin'), ['ROLE_ADMIN']);
        foreach (['page' => 'page', 'page_size' => 'pageSize'] as $parameter => $field) {
            $this->request('GET', $url.'?'.$parameter.'=2147483647');
            $this->assertJsonResponse($this->client->getResponse(), 200, 'RegistrationHistoryPage');
            self::assertSame(2147483647, $this->body()['pagination'][$field]);
            self::assertSame($seat, $this->body()['registration']['registrationId']);
            self::assertTrue($this->client->getResponse()->headers->hasCacheControlDirective('no-store'));

            $this->request('GET', $url.'?'.$parameter.'=2147483648');
            $this->assertJsonResponse($this->client->getResponse(), 422, 'ErrorResponse');
            self::assertSame('invalid_management_query', $this->body()['error']['code']);
        }
    }

    public function testHistoryPaginatesEqualTimestampsAndRequiresSession(): void
    {
        $author = $this->seedUser($this->email('history-author'));
        $seat = $this->seedSeat($this->eventId, $this->email('history-seat'), $author);
        $url = '/api/v1/admin/registrations/'.$seat.'/history';
        $this->request('GET', $url);
        self::assertResponseStatusCodeSame(401);
        $this->authenticate($this->email('history-admin'), ['ROLE_ADMIN']);
        $this->request('GET', $url.'?page_size[]=1');
        self::assertResponseStatusCodeSame(422);
        $this->db->executeStatement(
            "INSERT INTO registration_history(id, registration_id, from_status, to_status, actor_id, occurred_at)
             VALUES ('00000000-0000-4000-8000-000000000002', ?, 'pending_payment', 'confirmed', NULL, now()),
                    ('00000000-0000-4000-8000-000000000001', ?, NULL, 'pending_payment', ?, now())",
            [$seat, $seat, $author],
        );
        foreach ([1, 2] as $page) {
            $this->request('GET', $url.'?page_size=1&page='.$page);
            self::assertResponseIsSuccessful();
            $fact = $this->body()['timeline'][0];
            self::assertSame('registration:00000000-0000-4000-8000-00000000000'.$page, $fact['historyId']);
            self::assertSame(1 === $page ? $author : null, $fact['actorId']);
            self::assertSame(2, $this->body()['pagination']['totalItems']);
        }
    }

    #[TestDox('Администратор подчиняется тем же правилам границы 15 минут и истечения брони')]
    public function testAdministratorIsBoundByCutoffAndExpiryRules(): void
    {
        $lateEvent = 'cancel-access-late-'.bin2hex(random_bytes(5));
        $this->seedEvent($lateEvent, [
            'startsAt' => $this->absolute('+5 minutes'),
            'opensAt' => $this->absolute('-1 day'),
        ]);
        $author = $this->seedUser($this->email('admin-rules-author'));
        $closed = $this->seedSeat($lateEvent, $this->email('admin-rules-closed'), $author);
        $expired = $this->seedSeat($this->eventId, $this->email('admin-rules-expired'), $author, [
            'status' => 'pending_payment',
            'holdCreatedAt' => $this->absolute('-2 hours'),
            'holdExpiresAt' => $this->absolute('-1 minute'),
        ]);
        $this->authenticate($this->email('admin-rules'), ['ROLE_PARTICIPANT', 'ROLE_ADMIN']);

        $this->request('POST', '/api/v1/registrations/'.$closed.'/cancellation');
        $this->assertJsonResponse($this->client->getResponse(), 409, 'ErrorResponse');
        self::assertSame('cancellation_closed', $this->body()['error']['code']);
        self::assertSame('confirmed', $this->seatRow($closed)['status']);
        self::assertSame(0, $this->snapshotCount($closed));

        $this->request('POST', '/api/v1/registrations/'.$expired.'/cancellation');
        $this->assertJsonResponse($this->client->getResponse(), 409, 'ErrorResponse');
        $body = $this->body();
        self::assertSame('registration_not_cancellable', $body['error']['code']);
        self::assertSame(['reason' => 'expired'], $body['error']['details']);
        self::assertSame(0, $this->snapshotCount($expired));
    }

    #[TestDox('Организатору без своего места или авторства чужое место недоступно, а личные права сохраняются')]
    public function testOrganizerNeedsPersonalOrAuthorRelation(): void
    {
        $author = $this->seedUser($this->email('organizer-author'));
        $foreign = $this->seedSeat($this->eventId, $this->email('organizer-foreign'), $author);
        $organizerEmail = $this->email('organizer');
        $organizerId = $this->authenticate($organizerEmail, ['ROLE_PARTICIPANT', 'ROLE_ORGANIZER']);
        // Назначение организатором этого мероприятия есть, но права отмены не даёт.
        $this->db->executeStatement(
            'INSERT INTO organizer_assignment (event_id, organizer_source_id) VALUES (?, ?)',
            [$this->eventId, $organizerId],
        );

        $this->request('GET', '/api/v1/admin/registrations/'.$foreign.'/history');
        self::assertResponseStatusCodeSame(403);
        $this->request('POST', '/api/v1/registrations/'.$foreign.'/cancellation');
        $this->assertJsonResponse($this->client->getResponse(), 404, 'ErrorResponse');
        self::assertSame('registration_not_found', $this->body()['error']['code']);
        self::assertSame('confirmed', $this->seatRow($foreign)['status']);
        self::assertSame(0, $this->snapshotCount($foreign));

        // Личное право участника от роли не зависит.
        $own = $this->seedSeat($this->eventId, $organizerEmail, $author);
        self::assertSame('cancelled', $this->cancel($own)['status']);

        // Авторство группы тоже работает вместе с ролью организатора.
        $ownGroup = $this->seedGroup($this->eventId, $organizerId);
        $authored = $this->seedSeat($this->eventId, $this->email('organizer-colleague'), $organizerId, ['groupId' => $ownGroup]);
        self::assertSame('cancelled', $this->cancel($authored)['status']);
    }

    #[TestDox('Повтор другим допущенным пользователем сохраняет исполнителя и время первой отмены')]
    public function testActorIsSessionDerivedAndReplayKeepsTheDecision(): void
    {
        $authorEmail = $this->email('replay-author');
        $author = $this->seedUser($authorEmail);
        $group = $this->seedGroup($this->eventId, $author);
        $seat = $this->seedSeat($this->eventId, $this->email('replay-colleague'), $author, ['groupId' => $group]);

        $this->authenticate($this->email('replay-admin'), ['ROLE_PARTICIPANT', 'ROLE_ADMIN']);
        $first = $this->cancel($seat);
        $adminId = $this->currentUserId;
        self::assertSame($adminId, $this->snapshotActor($seat));

        // Тот же сценарий повторяет другой допущенный вызывающий — автор группы.
        $this->authenticate($authorEmail);
        $second = $this->cancel($seat);

        self::assertSame($first, $second, 'Повтор не пересчитывает исполнителя и время отмены.');
        self::assertSame($adminId, $this->snapshotActor($seat), 'Исполнитель первой отмены не меняется.');
        self::assertSame(1, $this->snapshotCount($seat));
        self::assertSame(1, $this->historyCount($seat));
    }

    #[TestDox('Право администратора на отмену не расширяет личные GET кабинета')]
    public function testAdministrativeCancellationDoesNotWidenPersonalReads(): void
    {
        $author = $this->seedUser($this->email('read-author'));
        $group = $this->seedGroup($this->eventId, $author);
        $seat = $this->seedSeat($this->eventId, $this->email('read-colleague'), $author, ['groupId' => $group]);
        $this->authenticate($this->email('read-admin'), ['ROLE_PARTICIPANT', 'ROLE_ADMIN']);

        $this->assertPersonalReadsStayClosed($seat, $group);

        self::assertSame('cancelled', $this->cancel($seat)['status']);
        $this->assertPersonalReadsStayClosed($seat, $group);
    }

    private function assertPersonalReadsStayClosed(string $seat, string $group): void
    {
        $this->request('GET', '/api/v1/en/me/registrations/'.$seat);
        $this->assertJsonResponse($this->client->getResponse(), 404, 'ErrorResponse');
        self::assertSame('registration_not_found', $this->body()['error']['code']);

        $this->request('GET', '/api/v1/en/me/registration-groups/'.$group);
        $this->assertJsonResponse($this->client->getResponse(), 404, 'ErrorResponse');
        self::assertSame('registration_group_not_found', $this->body()['error']['code']);

        $this->request('GET', '/api/v1/en/me/registrations');
        $this->assertJsonResponse($this->client->getResponse(), 200, 'MyRegistrationsResponse');
        self::assertSame([], $this->body()['items'], 'Личный список не превращается в общий реестр.');
    }

    /** @return array<string, mixed> */
    private function cancel(string $registrationId): array
    {
        $this->request('POST', '/api/v1/registrations/'.$registrationId.'/cancellation');
        $this->assertJsonResponse($this->client->getResponse(), 200, 'CancelRegistrationResponse');
        self::assertStringContainsString('no-store', (string) $this->client->getResponse()->headers->get('Cache-Control'));

        return $this->body()['cancellation'];
    }

    /** @param list<string> $roles @return string идентификатор пользователя */
    private function authenticate(string $email, array $roles = ['ROLE_PARTICIPANT']): string
    {
        $user = $this->seedUser($email);
        if (['ROLE_PARTICIPANT'] !== $roles) {
            $this->db->executeStatement('UPDATE identity_user SET roles = ? WHERE id = ?', [json_encode($roles, JSON_THROW_ON_ERROR), $user]);
        }
        $this->token = bin2hex(random_bytes(24));
        $this->db->executeStatement(
            "INSERT INTO identity_session(id, user_id, token_hash, expires_at) VALUES (gen_random_uuid(), ?, ?, clock_timestamp() + interval '1 hour')",
            [$user, hash('sha256', $this->token)],
        );
        $this->currentUserId = $user;
        $this->client->setServerParameter('HTTP_AUTHORIZATION', 'Bearer '.$this->token);

        return $user;
    }

    private function request(string $method, string $uri): void
    {
        $this->client->request(
            $method,
            $uri,
            server: ['HTTP_AUTHORIZATION' => 'Bearer '.$this->token, 'REMOTE_ADDR' => '198.51.100.31'],
        );
    }

    /** @return array<string, mixed> */
    private function body(): array
    {
        return json_decode((string) $this->client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
    }

    /** @return array<string, mixed> */
    private function seatRow(string $seatId): array
    {
        return (array) $this->db->fetchAssociative('SELECT status FROM registration WHERE id = ?', [$seatId]);
    }

    private function snapshotActor(string $seatId): string
    {
        return (string) $this->db->fetchOne('SELECT actor_id FROM registration_cancellation WHERE registration_id = ?', [$seatId]);
    }

    private function snapshotCount(string $seatId): int
    {
        return (int) $this->db->fetchOne('SELECT count(*) FROM registration_cancellation WHERE registration_id = ?', [$seatId]);
    }

    private function historyCount(string $seatId): int
    {
        return (int) $this->db->fetchOne('SELECT count(*) FROM registration_history WHERE registration_id = ?', [$seatId]);
    }

    /** Приводит относительное смещение фикстуры к абсолютному моменту для timestamptz. */
    private function absolute(string $moment): string
    {
        return (new \DateTimeImmutable($moment))->format('Y-m-d H:i:sP');
    }

    private function email(string $prefix): string
    {
        return 'cancel-access-'.$prefix.'-'.bin2hex(random_bytes(5)).'@example.org';
    }
}
