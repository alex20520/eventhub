<?php

declare(strict_types=1);

namespace App\Tests\Registration;

use App\Registration\Repository\SeatLedger;
use App\Registration\CreateRegistration;
use App\Registration\Entity\Registration;
use App\Registration\Entity\RegistrationGroup;
use App\Registration\Entity\RegistrationHistory;
use App\Registration\Entity\RegistrationRequestKey;
use App\Registration\SeatParticipant;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

#[TestDox('Схема журнала мест')]
final class SeatLedgerSchemaTest extends KernelTestCase
{
    use RegistrationFixtures;

    private string $sourceId;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->db = self::getContainer()->get(Connection::class);
        $this->sourceId = 'schema-'.bin2hex(random_bytes(6));
        $this->db->beginTransaction();
    }

    protected function tearDown(): void
    {
        if ($this->db->isTransactionActive()) {
            $this->db->rollBack();
        }
        self::ensureKernelShutdown();
    }

    #[TestDox('Миграция создаёт таблицы заявок, групп и ключей повтора с нужными столбцами')]
    public function testTablesAndColumnsExist(): void
    {
        $columns = $this->columns('registration');
        foreach ([
            'id' => 'uuid',
            'event_id' => 'character varying',
            'group_id' => 'uuid',
            'created_by' => 'uuid',
            'participant_id' => 'uuid',
            'normalized_email' => 'character varying',
            'participant_email_snapshot' => 'character varying',
            'participant_name_snapshot' => 'character varying',
            'status' => 'character varying',
            'price_amount_minor' => 'bigint',
            'price_currency' => 'character varying',
            'hold_created_at' => 'timestamp with time zone',
            'hold_expires_at' => 'timestamp with time zone',
            'confirmed_at' => 'timestamp with time zone',
            'cancelled_at' => 'timestamp with time zone',
            'expired_at' => 'timestamp with time zone',
            'created_at' => 'timestamp with time zone',
            'updated_at' => 'timestamp with time zone',
            'version' => 'integer',
        ] as $name => $type) {
            self::assertSame($type, $columns[$name] ?? null, 'Столбец registration.'.$name);
        }

        self::assertArrayHasKey('event_id', $this->columns('registration_group'));
        self::assertArrayHasKey('hold_expires_at', $this->columns('registration_group'));
        self::assertArrayHasKey('idempotency_key', $this->columns('registration_request_key'));
        self::assertArrayHasKey('request_hash', $this->columns('registration_request_key'));
        self::assertArrayHasKey('group_id', $this->columns('registration_request_key'));
        self::assertArrayHasKey('response_snapshot', $this->columns('registration_request_key'));
        self::assertArrayHasKey('occurred_at', $this->columns('registration_history'));

        $eventColumns = $this->columns('event_content');
        self::assertSame('character varying', $eventColumns['sync_status']);
        self::assertSame("'synced'", trim((string) $this->db->fetchOne(
            "SELECT column_default FROM information_schema.columns
             WHERE table_name = 'event_content' AND column_name = 'sync_status'",
        ), '::character varying'));
    }

    #[TestDox('Места связаны с событием, группой, автором и участником')]
    public function testReferences(): void
    {
        $references = $this->db->fetchAllAssociative(
            'SELECT kcu.column_name, ccu.table_name AS foreign_table
             FROM information_schema.table_constraints tc
             JOIN information_schema.key_column_usage kcu
                 ON kcu.constraint_name = tc.constraint_name AND kcu.table_schema = tc.table_schema
             JOIN information_schema.constraint_column_usage ccu
                 ON ccu.constraint_name = tc.constraint_name AND ccu.table_schema = tc.table_schema
             WHERE tc.table_name = ? AND tc.constraint_type = ?
             ORDER BY kcu.column_name',
            ['registration', 'FOREIGN KEY'],
        );

        self::assertSame([
            'created_by' => 'identity_user',
            'event_id' => 'event_content',
            'group_id' => 'registration_group',
            'participant_id' => 'identity_user',
        ], array_column($references, 'foreign_table', 'column_name'));
    }

    #[TestDox('Частичный уникальный индекс запрещает второе активное место для адреса')]
    public function testUniqueActiveSeatIndexDefinition(): void
    {
        $definition = (string) $this->db->fetchOne(
            "SELECT indexdef FROM pg_indexes WHERE tablename = 'registration' AND indexname = 'uniq_registration_active_seat'",
        );

        self::assertStringContainsString('UNIQUE', $definition);
        self::assertStringContainsString('event_id', $definition);
        self::assertStringContainsString('normalized_email', $definition);
        self::assertStringContainsString("'confirmed'", $definition);
        self::assertStringContainsString("'pending_payment'", $definition);
    }

    #[TestDox('База не даёт одному адресу занять два активных места на событие')]
    public function testSecondActiveSeatForSameEmailIsRejected(): void
    {
        $this->seedEvent($this->sourceId);
        $author = $this->seedUser('author@example.org');
        $this->seedSeat($this->sourceId, 'guest@example.org', $author);

        $this->expectException(UniqueConstraintViolationException::class);
        $this->seedSeat($this->sourceId, 'guest@example.org', $author);
    }

    #[TestDox('Отозванное и истёкшее места не удерживают адрес')]
    public function testFinishedSeatsDoNotHoldEmail(): void
    {
        $this->seedEvent($this->sourceId);
        $author = $this->seedUser('author@example.org');
        $this->seedSeat($this->sourceId, 'guest@example.org', $author, ['status' => 'cancelled']);
        $this->seedSeat($this->sourceId, 'guest@example.org', $author, ['status' => 'expired']);
        $this->seedSeat($this->sourceId, 'guest@example.org', $author, ['status' => 'confirmed']);

        self::assertSame(1, $this->countSeats($this->sourceId, 'confirmed'));
    }

    #[TestDox('Коллега входит с тем же адресом и видит место, созданное для него')]
    public function testColleagueSeesSeatReservedForTheirEmail(): void
    {
        $this->seedEvent($this->sourceId);
        $author = $this->seedUser('author@example.org');
        $seatId = $this->seedSeat($this->sourceId, 'colleague@example.org', $author);
        $colleague = $this->seedUser('Colleague@Example.org ');
        self::assertNull($this->db->fetchOne('SELECT participant_id FROM registration WHERE id = ?', [$seatId]));

        $ledger = self::getContainer()->get(SeatLedger::class);
        $visible = $ledger->seatsVisibleTo($colleague, 'colleague@example.org');

        self::assertSame([$seatId], array_column($visible, 'registration_id'));
        self::assertSame('confirmed', $visible[0]['status']);
    }

    #[TestDox('Место другого автора без совпадения адреса не видно')]
    public function testSeatsOfAnotherAuthorStayHidden(): void
    {
        $this->seedEvent($this->sourceId);
        $author = $this->seedUser('author@example.org');
        $stranger = $this->seedUser('stranger@example.org');
        $this->seedSeat($this->sourceId, 'guest@example.org', $author);

        self::assertSame([], self::getContainer()->get(SeatLedger::class)->seatsVisibleTo($stranger, 'stranger@example.org'));
    }

    #[TestDox('ORM сохраняет группу, место, историю и неизменяемый результат в управляемой схеме')]
    public function testOrmPersistsAllRegistrationEntities(): void
    {
        $this->seedEvent($this->sourceId);
        $author = $this->seedUser('orm-author@example.org');
        $result = self::getContainer()->get(CreateRegistration::class)->create(
            $author, 'orm-author@example.org', $this->sourceId,
            [new SeatParticipant('ORM participant', 'orm-participant@example.org')], 'orm-key',
        );
        $manager = self::getContainer()->get(EntityManagerInterface::class);
        foreach ([Registration::class, RegistrationGroup::class, RegistrationRequestKey::class, RegistrationHistory::class] as $entity) {
            self::assertFalse($manager->getClassMetadata($entity)->isMappedSuperclass);
        }
        self::assertInstanceOf(RegistrationGroup::class, $manager->find(RegistrationGroup::class, $result->groupId));
        self::assertInstanceOf(Registration::class, $manager->find(Registration::class, $result->seats[0]->registrationId));
        $snapshot = $this->db->fetchOne('SELECT response_snapshot FROM registration_request_key WHERE group_id = ?', [$result->groupId]);
        self::assertSame($result->snapshot(), json_decode($snapshot, true, 512, JSON_THROW_ON_ERROR));
        self::assertSame('confirmed', $this->db->fetchOne('SELECT to_status FROM registration_history WHERE registration_id = ?', [$result->seats[0]->registrationId]));
    }

    /** @return array<string, string> */
    private function columns(string $table): array
    {
        $rows = $this->db->fetchAllAssociative(
            'SELECT column_name, data_type FROM information_schema.columns WHERE table_name = ?',
            [$table],
        );

        return array_column($rows, 'data_type', 'column_name');
    }
}
