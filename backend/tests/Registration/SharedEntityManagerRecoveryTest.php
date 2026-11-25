<?php

declare(strict_types=1);

namespace App\Tests\Registration;

use App\Event\Entity\Venue;
use App\Event\VenueContent;
use App\Registration\CreateRegistration;
use App\Registration\SeatParticipant;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

#[TestDox('Восстановление общего EntityManager после сбоя заявки')]
final class SharedEntityManagerRecoveryTest extends KernelTestCase
{
    use RegistrationFixtures;

    private CreateRegistration $createRegistration;
    private string $sourceId;
    private string $authorId;
    private string $authorEmail;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->db = self::getContainer()->get(Connection::class);
        $this->db->beginTransaction();
        $this->createRegistration = self::getContainer()->get(CreateRegistration::class);
        $this->sourceId = 'shared-manager-'.bin2hex(random_bytes(6));
        $this->authorEmail = 'author-'.bin2hex(random_bytes(6)).'@example.org';
        $this->authorId = $this->seedUser($this->authorEmail);
    }

    protected function tearDown(): void
    {
        if ($this->db->isTransactionActive()) {
            $this->db->rollBack();
        }
        self::ensureKernelShutdown();
    }

    #[TestDox('После ошибки финального flush общие ORM-клиенты пишут и читают без перезапуска ядра')]
    public function testSharedManagersRemainUsableAfterFinalFlushFailure(): void
    {
        $this->seedEvent($this->sourceId);
        $manager = self::getContainer()->get(EntityManagerInterface::class);
        $registryManager = self::getContainer()->get(ManagerRegistry::class)->getManager();
        self::assertInstanceOf(EntityManagerInterface::class, $registryManager);

        $participantEmail = 'participant-'.bin2hex(random_bytes(6)).'@example.org';
        $idempotencyKey = 'shared-recovery-'.bin2hex(random_bytes(6));
        $constraint = 'test_reject_name_'.bin2hex(random_bytes(6));
        $this->db->executeStatement(
            "ALTER TABLE registration ADD CONSTRAINT {$constraint} CHECK (participant_name_snapshot <> 'FAIL')",
        );

        try {
            $this->createRegistration->create(
                $this->authorId,
                $this->authorEmail,
                $this->sourceId,
                [new SeatParticipant('FAIL', $participantEmail)],
                $idempotencyKey,
            );
            self::fail('Expected a final database constraint failure.');
        } catch (DriverException $exception) {
            self::assertSame('23514', $exception->getSQLState());
            self::assertSame(0, (int) $this->db->fetchOne(
                'SELECT count(*) FROM registration_group WHERE event_id = ?',
                [$this->sourceId],
            ));
            self::assertSame(0, $this->countSeats($this->sourceId));
            self::assertSame(0, (int) $this->db->fetchOne(
                'SELECT count(*) FROM registration_request_key WHERE idempotency_key = ?',
                [$idempotencyKey],
            ));
            self::assertSame(0, (int) $this->db->fetchOne(
                'SELECT count(*) FROM registration_history h
                 JOIN registration r ON r.id = h.registration_id WHERE r.event_id = ?',
                [$this->sourceId],
            ));
            self::assertSame(0, (int) $this->db->fetchOne(
                'SELECT count(*) FROM email_delivery WHERE payload::text LIKE ?',
                ['%'.$this->sourceId.'%'],
            ));
        } finally {
            $this->db->executeStatement("ALTER TABLE registration DROP CONSTRAINT {$constraint}");
        }

        self::assertTrue($manager->isOpen());
        self::assertTrue($registryManager->isOpen());

        $venueId = $this->sourceId.'-venue';
        $manager->persist(new Venue(new VenueContent(
            sourceId: $venueId,
            sourceVersion: 1,
            name: 'Recovered venue',
            cityCode: 'msk',
            address: null,
            timezone: 'Europe/Moscow',
        )));
        $manager->flush();

        $storedVenue = $registryManager->createQuery(
            'SELECT venue FROM '.Venue::class.' venue WHERE venue.sourceId = :sourceId',
        )->setParameter('sourceId', $venueId)->getSingleResult();
        self::assertInstanceOf(Venue::class, $storedVenue);
        self::assertSame($venueId, $storedVenue->getSourceId());

        $result = $this->createRegistration->create(
            $this->authorId,
            $this->authorEmail,
            $this->sourceId,
            [new SeatParticipant('Recovered', $participantEmail)],
            $idempotencyKey,
        );
        self::assertCount(1, $result->seats);
        self::assertSame($this->sourceId, $result->eventId);
        self::assertSame(1, $this->countSeats($this->sourceId));
    }
}
