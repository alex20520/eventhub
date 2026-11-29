<?php

declare(strict_types=1);

namespace App\Tests\Registration;

use App\Identity\EmailAddress;
use App\Identity\Participant;
use App\Registration\Entity\Registration;
use App\Registration\Entity\RegistrationGroup;
use App\Registration\RegistrationAccess;
use App\Registration\RegistrationStatus;
use App\Registration\Repository\MyRegistrationRepository;
use App\Registration\Repository\SeatLedger;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

#[TestDox('Доступ к собственным и созданным местам')]
final class MyRegistrationAccessTest extends KernelTestCase
{
    use RegistrationFixtures;

    private MyRegistrationRepository $seats;
    private RegistrationAccess $access;
    private EntityManagerInterface $manager;
    private string $eventId;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->db = self::getContainer()->get(Connection::class);
        $this->manager = self::getContainer()->get(EntityManagerInterface::class);
        // Сервисы читающего слоя ещё не подключены к маршрутам, поэтому контейнер
        // не держит их до применения задач 1.2–1.4; собираем их с общим EntityManager.
        $this->seats = new MyRegistrationRepository($this->manager);
        $this->access = new RegistrationAccess();
        $this->db->beginTransaction();
        $this->eventId = 'access-'.bin2hex(random_bytes(5));
        $this->seedEvent($this->eventId);
    }

    protected function tearDown(): void
    {
        if ($this->db->isTransactionActive()) {
            $this->db->rollBack();
        }
        parent::tearDown();
    }

    #[TestDox('Коллега видит своё место после первого входа, хотя оно создано без привязки к аккаунту')]
    public function testColleagueSeesSeatReservedBeforeFirstLogin(): void
    {
        $author = $this->seedUser('access-author@example.org');
        $seat = $this->seedSeat($this->eventId, 'Access-Colleague@Example.org', $author);
        $colleagueId = $this->seedUser('access-colleague@example.org');
        self::assertNull($this->db->fetchOne('SELECT participant_id FROM registration WHERE id = ?', [$seat]));

        $colleague = $this->participant($colleagueId, 'Access-Colleague@Example.org');
        $visible = $this->seats->findVisibleTo($colleague);

        self::assertSame([$seat], $this->identifiers($visible));
        self::assertTrue($this->access->canViewSeat($colleague, $visible[0]));

        $authorSeats = $this->seats->findVisibleTo($this->participant($author, 'access-author@example.org'));
        self::assertSame([$seat], $this->identifiers($authorSeats), 'Представитель продолжает видеть созданную группу.');
    }

    #[TestDox('Собственные и созданные места объединяются без дублей')]
    public function testOwnAndAuthoredSeatsAreMergedWithoutDuplicates(): void
    {
        $author = $this->seedUser('merge-author@example.org');
        $other = $this->seedUser('merge-other@example.org');
        $group = $this->seedGroup($this->eventId, $author);
        $ownSeat = $this->seedSeat($this->eventId, 'merge-author@example.org', $author, ['groupId' => $group]);
        $colleagueSeat = $this->seedSeat($this->eventId, 'merge-colleague@example.org', $author, ['groupId' => $group]);

        $otherEvent = $this->eventId.'-other';
        $this->seedEvent($otherEvent);
        $seatInForeignKeyGroup = $this->seedSeat($otherEvent, 'merge-author@example.org', $other);

        $authorUser = $this->participant($author, 'merge-author@example.org');
        $visible = $this->seats->findVisibleTo($authorUser);

        self::assertEqualsCanonicalizing([$ownSeat, $colleagueSeat, $seatInForeignKeyGroup], $this->identifiers($visible));
        self::assertCount(3, $visible, 'Место автора-участника не дублируется.');
        foreach ($visible as $seat) {
            self::assertTrue($this->access->canViewSeat($authorUser, $seat));
        }

        $colleague = $this->participant($this->seedUser('merge-colleague@example.org'), 'merge-colleague@example.org');
        self::assertSame([$colleagueSeat], $this->identifiers($this->seats->findVisibleTo($colleague)));
    }

    #[TestDox('Полная группа доступна только её автору')]
    public function testWholeGroupIsVisibleOnlyToItsAuthor(): void
    {
        $authorId = $this->seedUser('group-author@example.org');
        $groupId = $this->seedGroup($this->eventId, $authorId);
        $colleagueSeat = $this->seedSeat($this->eventId, 'group-colleague@example.org', $authorId, ['groupId' => $groupId]);
        $this->seedSeat($this->eventId, 'group-second@example.org', $authorId, ['groupId' => $groupId]);

        $group = $this->manager->find(RegistrationGroup::class, $groupId);
        self::assertInstanceOf(RegistrationGroup::class, $group);

        $author = $this->participant($authorId, 'group-author@example.org');
        $colleague = $this->participant($this->seedUser('group-colleague@example.org'), 'group-colleague@example.org');

        self::assertTrue($this->access->canViewGroup($author, $group));
        self::assertFalse($this->access->canViewGroup($colleague, $group), 'Коллега не получает состав группы.');
        self::assertSame([$colleagueSeat], $this->identifiers($this->seats->findVisibleTo($colleague)));
    }

    #[TestDox('Роли администратора и организатора не расширяют личный кабинет')]
    public function testPrivilegedRolesDoNotWidenPersonalAccess(): void
    {
        $authorId = $this->seedUser('role-author@example.org');
        $groupId = $this->seedGroup($this->eventId, $authorId);
        $seatId = $this->seedSeat($this->eventId, 'role-colleague@example.org', $authorId, ['groupId' => $groupId]);

        $adminId = $this->seedUser('role-admin@example.org');
        $this->db->executeStatement('UPDATE identity_user SET roles = ? WHERE id = ?', ['["ROLE_ADMIN"]', $adminId]);
        $organizerId = $this->seedUser('role-organizer@example.org');
        $this->db->executeStatement('UPDATE identity_user SET roles = ? WHERE id = ?', ['["ROLE_ORGANIZER"]', $organizerId]);

        $seat = $this->manager->find(Registration::class, $seatId);
        $group = $this->manager->find(RegistrationGroup::class, $groupId);
        self::assertInstanceOf(Registration::class, $seat);
        self::assertInstanceOf(RegistrationGroup::class, $group);

        foreach ([
            $this->participant($adminId, 'role-admin@example.org', ['ROLE_ADMIN']),
            $this->participant($organizerId, 'role-organizer@example.org', ['ROLE_ORGANIZER']),
        ] as $privileged) {
            self::assertSame([], $this->seats->findVisibleTo($privileged));
            self::assertFalse($this->access->canViewSeat($privileged, $seat));
            self::assertFalse($this->access->canViewGroup($privileged, $group));
        }

        $adminGroup = $this->seedGroup($this->eventId, $adminId);
        $adminSeat = $this->seedSeat($this->eventId, 'role-admin-guest@example.org', $adminId, ['groupId' => $adminGroup]);
        $admin = $this->participant($adminId, 'role-admin@example.org', ['ROLE_ADMIN']);

        self::assertSame([$adminSeat], $this->identifiers($this->seats->findVisibleTo($admin)), 'Администратор видит только созданное им место.');
        self::assertFalse($this->access->canViewSeat($admin, $seat));
    }

    #[TestDox('Отменённые и истёкшие места прошедшего мероприятия остаются доступны')]
    public function testHistoricalSeatsRemainAccessible(): void
    {
        $pastEvent = $this->eventId.'-past';
        $this->seedEvent($pastEvent, ['startsAt' => (new \DateTimeImmutable('-10 days'))->format('Y-m-d H:i:sP')]);
        $author = $this->seedUser('past-author@example.org');
        $email = 'past-colleague@example.org';
        $cancelled = $this->seedSeat($pastEvent, $email, $author, ['status' => 'cancelled']);
        $expired = $this->seedSeat($pastEvent, $email, $author, ['status' => 'expired']);
        $pending = $this->seedSeat($pastEvent, $email, $author, [
            'status' => 'pending_payment',
            'holdCreatedAt' => (new \DateTimeImmutable('-2 days'))->format('Y-m-d H:i:sP'),
            'holdExpiresAt' => (new \DateTimeImmutable('-1 day'))->format('Y-m-d H:i:sP'),
        ]);

        $colleague = $this->participant($this->seedUser($email), $email);
        $visible = $this->seats->findVisibleTo($colleague);

        self::assertEqualsCanonicalizing([$cancelled, $expired, $pending], $this->identifiers($visible));
        self::assertEquals([
            $cancelled => RegistrationStatus::Cancelled->value,
            $expired => RegistrationStatus::Expired->value,
            $pending => RegistrationStatus::PendingPayment->value,
        ], $this->statusesByIdentifier($visible));
        foreach ($visible as $seat) {
            self::assertTrue($this->access->canViewSeat($colleague, $seat));
        }

        self::assertSame(
            [],
            self::getContainer()->get(SeatLedger::class)->seatsVisibleTo($colleague->id, $email),
            'Журнал занятости не считает исторические места занятыми.',
        );
    }

    /** @param list<Registration> $seats
     *  @return list<string>
     */
    private function identifiers(array $seats): array
    {
        return array_map(static fn (Registration $seat): string => $seat->getId(), $seats);
    }

    /** @param list<Registration> $seats
     *  @return array<string, string>
     */
    private function statusesByIdentifier(array $seats): array
    {
        $statuses = [];
        foreach ($seats as $seat) {
            $statuses[$seat->getId()] = $seat->getStatus()->value;
        }

        return $statuses;
    }

    /** @param list<string> $roles */
    private function participant(string $id, string $email, array $roles = []): Participant
    {
        return new Participant(
            $id,
            EmailAddress::normalize($email),
            $roles,
            'session-'.bin2hex(random_bytes(4)),
            '2030-01-01T00:00:00+00:00',
        );
    }
}
