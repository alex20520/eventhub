<?php

declare(strict_types=1);

namespace App\Tests\Registration;

use App\Event\Entity\Event;
use App\Registration\Entity\Registration;
use App\Registration\Entity\RegistrationCancellation;
use App\Registration\RegistrationStatus;
use App\Registration\Type\DateTimeImmutableMicroType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\Types\Type;
use Doctrine\DBAL\Types\Types;
use Doctrine\Migrations\Configuration\Connection\ExistingConnection;
use Doctrine\Migrations\Configuration\Migration\ConfigurationArray;
use Doctrine\Migrations\DependencyFactory;
use Doctrine\Migrations\Tools\Console\Command\MigrateCommand;
use Doctrine\ORM\EntityManagerInterface;
use DoctrineMigrations\Version20261127091635;
use DoctrineMigrations\Version20261129194932;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * Covers task 2.1 only: the stored cancellation snapshot and the widening
 * migration. The cancellation command, its clock and refunds belong to later
 * tasks.
 */
#[TestDox('Снимок отмены и точность cancelled_at')]
final class CancellationMigrationTest extends KernelTestCase
{
    use RegistrationFixtures;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->db = self::getContainer()->get(Connection::class);
    }

    protected function tearDown(): void
    {
        if ($this->db->isTransactionActive()) {
            $this->db->rollBack();
        }
        self::ensureKernelShutdown();
    }

    #[TestDox('Расширяющая миграция сохраняет места, историю, цены и сроки и добавляет снимок отмены')]
    public function testMigrationKeepsExistingRegistrationDataAndAddsCancellationSnapshot(): void
    {
        $schema = 'cancellation_migration_'.bin2hex(random_bytes(8));
        $this->db->beginTransaction();

        try {
            $this->db->executeStatement('CREATE SCHEMA '.$schema);
            $this->db->executeStatement('SET LOCAL search_path TO '.$schema);

            // Data written by the previous release, before the widening change.
            $this->migrateTo(Version20261127091635::class);

            $sourceId = 'cancel-migration-'.bin2hex(random_bytes(4));
            $this->seedEvent($sourceId, [
                'startsAt' => '2026-12-10 18:00:00+00',
                'priceAmountMinor' => 250000,
                'priceCurrency' => 'EUR',
            ]);
            $author = $this->seedUser('cancel-migration-author@example.org');
            $seatId = $this->seedSeat($sourceId, 'cancel-migration-guest@example.org', $author, [
                'groupId' => $this->seedLegacyGroup($sourceId, $author),
                'status' => RegistrationStatus::Cancelled->value,
                'holdCreatedAt' => '2026-11-29 09:00:00+00',
                'holdExpiresAt' => '2026-11-29 09:30:00+00',
            ]);
            $this->db->executeStatement(
                "UPDATE registration
                 SET price_amount_minor = 150000, price_currency = 'EUR',
                     cancelled_at = '2026-12-01 10:20:30+03', updated_at = '2026-12-01 10:20:30+03'
                 WHERE id = ?",
                [$seatId],
            );
            $this->db->executeStatement(
                "INSERT INTO registration_history (id, registration_id, from_status, to_status, actor_id, occurred_at)
                 VALUES (gen_random_uuid(), ?, 'confirmed', 'cancelled', ?, '2026-12-01 10:20:30+03')",
                [$seatId, $author],
            );
            // An active hold must survive the widening migration as well.
            $holdSeatId = $this->seedSeat($sourceId, 'cancel-migration-hold@example.org', $author, [
                'groupId' => $this->seedLegacyGroup($sourceId, $author),
                'status' => RegistrationStatus::PendingPayment->value,
                'holdCreatedAt' => '2026-11-29 09:00:00+00',
                'holdExpiresAt' => '2026-11-29 09:30:00+00',
            ]);
            $this->db->executeStatement(
                "UPDATE registration SET price_amount_minor = 9900, price_currency = 'EUR' WHERE id = ?",
                [$holdSeatId],
            );
            $this->db->executeStatement(
                "INSERT INTO registration_history (id, registration_id, from_status, to_status, actor_id, occurred_at)
                 VALUES (gen_random_uuid(), ?, NULL, 'pending_payment', ?, '2026-11-29 09:00:00+00')",
                [$holdSeatId, $author],
            );

            $registrationBefore = $this->registrationRows($sourceId);
            $historyBefore = $this->db->fetchAllAssociative(
                'SELECT * FROM registration_history WHERE registration_id IN (?, ?) ORDER BY occurred_at, id',
                [$seatId, $holdSeatId],
            );
            $eventBefore = $this->db->fetchAssociative(
                'SELECT price_amount_minor, price_currency, starts_at FROM event_content WHERE source_id = ?',
                [$sourceId],
            );

            $this->migrateTo(Version20261129194932::class);

            $registrationAfter = $this->registrationRows($sourceId);
            self::assertSame($registrationBefore, $registrationAfter, 'Существующие места не меняются');
            self::assertSame($historyBefore, $this->db->fetchAllAssociative(
                'SELECT * FROM registration_history WHERE registration_id IN (?, ?) ORDER BY occurred_at, id',
                [$seatId, $holdSeatId],
            ), 'История регистрации не меняется');
            $afterById = array_column($registrationAfter, null, 'id');
            self::assertSame(150000, (int) $afterById[$seatId]['price_amount_minor'], 'Сохранённая цена отменённого места не меняется');
            self::assertSame(9900, (int) $afterById[$holdSeatId]['price_amount_minor'], 'Сохранённая цена брони не меняется');
            self::assertSame(['2026-11-29 09:00:00+00', '2026-11-29 09:30:00+00'], [
                $afterById[$holdSeatId]['hold_created_at'],
                $afterById[$holdSeatId]['hold_expires_at'],
            ], 'Первоначальный срок брони сохраняется');
            self::assertSame($eventBefore, $this->db->fetchAssociative(
                'SELECT price_amount_minor, price_currency, starts_at FROM event_content WHERE source_id = ?',
                [$sourceId],
            ), 'Сохранённые цена и начало события не меняются');
            self::assertSame(
                '2026-12-01 07:20:30.000000',
                $this->db->fetchOne(
                    "SELECT to_char(cancelled_at AT TIME ZONE 'UTC', 'YYYY-MM-DD HH24:MI:SS.US') FROM registration WHERE id = ?",
                    [$seatId],
                ),
                'Существующий секундный момент остаётся тем же с .000000',
            );

            self::assertSame(6, $this->datetimePrecision('registration', 'cancelled_at'), 'cancelled_at места хранит микросекунды');
            self::assertSame(6, $this->datetimePrecision('registration_cancellation', 'cancelled_at'), 'cancelled_at снимка хранит микросекунды');
            foreach ([
                ['registration', 'created_at'],
                ['registration', 'updated_at'],
                ['registration', 'hold_expires_at'],
                ['registration_group', 'hold_expires_at'],
                ['registration_history', 'occurred_at'],
                ['event_content', 'starts_at'],
            ] as [$table, $column]) {
                self::assertSame(0, $this->datetimePrecision($table, $column), $table.'.'.$column.' остаётся секундным');
            }
            self::assertSame(
                'timestamp with time zone',
                $this->db->fetchOne(
                    'SELECT data_type FROM information_schema.columns
                     WHERE table_schema = ? AND table_name = ? AND column_name = ?',
                    [$schema, 'registration_cancellation', 'cancelled_at'],
                ),
            );
            self::assertSame([
                'actor_id' => 'uuid',
                'cancellation_id' => 'uuid',
                'cancelled_at' => 'timestamp with time zone',
                'event_source_version' => 'bigint',
                'refund_window' => 'character varying',
                'registration_id' => 'uuid',
                'starts_at_at_cancellation' => 'timestamp with time zone',
            ], $this->columnTypes('registration_cancellation'));

            self::assertSame([
                'actor_id' => ['identity_user', 'RESTRICT'],
                'registration_id' => ['registration', 'CASCADE'],
            ], $this->foreignKeys('registration_cancellation'));
            self::assertStringContainsString('UNIQUE', (string) $this->db->fetchOne(
                'SELECT indexdef FROM pg_indexes WHERE schemaname = ? AND tablename = ? AND indexname = ?',
                [$schema, 'registration_cancellation', 'uniq_registration_cancellation_seat'],
            ));

            $firstId = (string) $this->db->fetchOne('SELECT gen_random_uuid()');
            $this->insertCancellation($firstId, $seatId, $author, '2026-12-01 10:20:30.123456+03', 'at_or_before_24h');
            self::assertSame(
                '2026-12-01 07:20:30.123456',
                $this->db->fetchOne(
                    "SELECT to_char(cancelled_at AT TIME ZONE 'UTC', 'YYYY-MM-DD HH24:MI:SS.US')
                     FROM registration_cancellation WHERE cancellation_id = ?",
                    [$firstId],
                ),
                'Снимок хранит микросекунды как есть',
            );

            // A rejected statement aborts the transaction, so each negative
            // probe runs under its own savepoint.
            $this->db->executeStatement('SAVEPOINT unique_probe');
            try {
                $this->insertCancellation((string) $this->db->fetchOne('SELECT gen_random_uuid()'), $seatId, $author, '2026-12-02 10:20:30+03', 'less_than_24h');
                self::fail('Второе место отмены для одного места должно нарушать уникальность');
            } catch (UniqueConstraintViolationException) {
                self::addToAssertionCount(1);
            } finally {
                $this->db->executeStatement('ROLLBACK TO SAVEPOINT unique_probe');
            }

            $this->db->executeStatement('SAVEPOINT window_probe');
            try {
                $this->insertCancellation((string) $this->db->fetchOne('SELECT gen_random_uuid()'), $seatId, $author, '2026-12-02 10:20:30+03', 'invented_window');
                self::fail('Неизвестный результат окна должен нарушать ограничение');
            } catch (Exception $exception) {
                self::assertStringContainsString('registration_cancellation_window_check', $exception->getMessage());
            } finally {
                $this->db->executeStatement('ROLLBACK TO SAVEPOINT window_probe');
            }
        } finally {
            if ($this->db->isTransactionActive()) {
                $this->db->rollBack();
            }
        }
    }

    #[TestDox('ORM пишет, читает и обновляет дробные cancelled_at, не трогая секундные значения')]
    public function testOrmRoundTripKeepsMicrosecondsForBothCancellationTimestamps(): void
    {
        $this->db->beginTransaction();

        $sourceId = 'cancel-orm-'.bin2hex(random_bytes(4));
        $this->seedEvent($sourceId, ['startsAt' => '2026-12-10 18:00:00+00']);
        $author = $this->seedUser('cancel-orm-author@example.org');
        $earlySeatId = $this->seedSeat($sourceId, 'cancel-orm-early@example.org', $author);
        $lateSeatId = $this->seedSeat($sourceId, 'cancel-orm-late@example.org', $author);
        $legacySeatId = $this->seedSeat($sourceId, 'cancel-orm-legacy@example.org', $author);
        $this->db->executeStatement(
            "UPDATE registration SET cancelled_at = '2026-12-02 11:22:33+00' WHERE id = ?",
            [$legacySeatId],
        );

        $manager = self::getContainer()->get(EntityManagerInterface::class);
        $cancellationType = Type::getType(DateTimeImmutableMicroType::NAME);
        self::assertSame(
            'TIMESTAMP(6) WITH TIME ZONE',
            $cancellationType->getSQLDeclaration(['precision' => 6], $this->db->getDatabasePlatform()),
        );
        self::assertSame(
            'TIMESTAMP(0) WITH TIME ZONE',
            Type::getType(Types::DATETIMETZ_IMMUTABLE)->getSQLDeclaration(['precision' => null], $this->db->getDatabasePlatform()),
            'Остальные даты продолжают объявляться секундными',
        );
        $moscowMoment = new \DateTimeImmutable('2026-12-05 13:15:30.123456', new \DateTimeZone('Europe/Moscow'));
        $normalized = $cancellationType->convertToPHPValue($moscowMoment, $this->db->getDatabasePlatform());
        self::assertSame('2026-12-05 10:15:30.123456 UTC', $normalized?->format('Y-m-d H:i:s.u e'), 'Готовый DateTimeImmutable тоже нормализуется к UTC');
        self::assertSame(DateTimeImmutableMicroType::NAME, $manager->getClassMetadata(Registration::class)->getFieldMapping('cancelledAt')->type);
        self::assertSame(DateTimeImmutableMicroType::NAME, $manager->getClassMetadata(RegistrationCancellation::class)->getFieldMapping('cancelledAt')->type);

        $event = $manager->find(Event::class, $sourceId);
        self::assertInstanceOf(Event::class, $event);
        $startsAt = new \DateTimeImmutable((string) $this->db->fetchOne(
            'SELECT starts_at::text FROM event_content WHERE source_id = ?',
            [$sourceId],
        ));

        $earlyCancellation = new RegistrationCancellation(
            (string) $this->db->fetchOne('SELECT gen_random_uuid()'),
            $this->seat($manager, $earlySeatId),
            $author,
            new \DateTimeImmutable('2026-12-05 13:15:30.123456', new \DateTimeZone('Europe/Moscow')),
            $startsAt,
            $event->getSourceVersion(),
        );
        $lateCancellation = new RegistrationCancellation(
            (string) $this->db->fetchOne('SELECT gen_random_uuid()'),
            $this->seat($manager, $lateSeatId),
            $author,
            new \DateTimeImmutable('2026-12-10 12:00:00.000001', new \DateTimeZone('UTC')),
            $startsAt,
            $event->getSourceVersion(),
        );
        $manager->persist($earlyCancellation);
        $manager->persist($lateCancellation);
        $manager->flush();
        $manager->clear();

        $early = $manager->find(RegistrationCancellation::class, $earlyCancellation->getCancellationId());
        self::assertInstanceOf(RegistrationCancellation::class, $early);
        self::assertSame('2026-12-05 10:15:30.123456', $early->getCancelledAt()->format('Y-m-d H:i:s.u'), 'Момент отмены нормализован к UTC без потери дроби');
        self::assertSame('UTC', $early->getCancelledAt()->getTimezone()->getName());
        self::assertSame('at_or_before_24h', $early->getRefundWindow()->value);
        self::assertSame('2026-12-10 18:00:00.000000', $early->getStartsAtAtCancellation()->format('Y-m-d H:i:s.u'));
        self::assertSame($author, $early->getActorId());
        self::assertSame($event->getSourceVersion(), $early->getEventSourceVersion());

        $late = $manager->find(RegistrationCancellation::class, $lateCancellation->getCancellationId());
        self::assertInstanceOf(RegistrationCancellation::class, $late);
        self::assertSame('2026-12-10 12:00:00.000001', $late->getCancelledAt()->format('Y-m-d H:i:s.u'));
        self::assertSame('less_than_24h', $late->getRefundWindow()->value);

        self::assertSame([
            '2026-12-05 10:15:30.123456',
            '2026-12-10 12:00:00.000001',
        ], $this->db->fetchFirstColumn(
            "SELECT to_char(cancelled_at AT TIME ZONE 'UTC', 'YYYY-MM-DD HH24:MI:SS.US')
             FROM registration_cancellation WHERE cancellation_id IN (?, ?) ORDER BY cancelled_at",
            [$early->getCancellationId(), $late->getCancellationId()],
        ));

        // The seat keeps its own representation of the same moment; the
        // cancellation command (task 2.2) will mark the managed seat and let
        // the ordinary UnitOfWork flush write it. Until the domain cancel()
        // exists, the test sets the private field directly instead of adding a
        // public setter only for the test, so the regular flush path is still
        // the one being verified.
        $managedSeat = $this->seat($manager, $earlySeatId);
        new \ReflectionProperty(Registration::class, 'cancelledAt')->setValue(
            $managedSeat,
            new \DateTimeImmutable('2026-12-06 08:09:10.654321', new \DateTimeZone('UTC')),
        );
        $manager->flush();
        $manager->clear();

        $updatedSeat = $this->seat($manager, $earlySeatId);
        self::assertSame('2026-12-06 08:09:10.654321', $updatedSeat->getCancelledAt()?->format('Y-m-d H:i:s.u'));
        self::assertSame(
            '2026-12-06 08:09:10.654321',
            $this->db->fetchOne(
                "SELECT to_char(cancelled_at AT TIME ZONE 'UTC', 'YYYY-MM-DD HH24:MI:SS.US') FROM registration WHERE id = ?",
                [$earlySeatId],
            ),
            'Обновление через ORM сохраняет дробь',
        );

        $legacySeat = $this->seat($manager, $legacySeatId);
        self::assertSame('2026-12-02 11:22:33.000000', $legacySeat->getCancelledAt()?->format('Y-m-d H:i:s.u'));
        self::assertSame(RegistrationStatus::Confirmed, $legacySeat->getStatus());
    }

    /** @return list<array<string, mixed>> */
    private function registrationRows(string $sourceId): array
    {
        return $this->db->fetchAllAssociative(
            'SELECT id, event_id, group_id, created_by, participant_id, normalized_email,
                    participant_email_snapshot, participant_name_snapshot, status, price_amount_minor,
                    price_currency, hold_created_at, hold_expires_at, confirmed_at, cancelled_at,
                    expired_at, created_at, updated_at, version
             FROM registration WHERE event_id = ? ORDER BY id',
            [$sourceId],
        );
    }

    /** @return array<string, string> */
    private function columnTypes(string $table): array
    {
        $rows = $this->db->fetchAllAssociative(
            'SELECT column_name, data_type FROM information_schema.columns
             WHERE table_schema = current_schema() AND table_name = ? ORDER BY column_name',
            [$table],
        );

        return array_column($rows, 'data_type', 'column_name');
    }

    private function datetimePrecision(string $table, string $column): int
    {
        return (int) $this->db->fetchOne(
            'SELECT datetime_precision FROM information_schema.columns
             WHERE table_schema = current_schema() AND table_name = ? AND column_name = ?',
            [$table, $column],
        );
    }

    /** @return array<string, array{0: string, 1: string}> */
    private function foreignKeys(string $table): array
    {
        $rows = $this->db->fetchAllAssociative(
            'SELECT kcu.column_name, ccu.table_name AS foreign_table, rc.delete_rule
             FROM information_schema.table_constraints tc
             JOIN information_schema.key_column_usage kcu
                 ON kcu.constraint_name = tc.constraint_name AND kcu.constraint_schema = tc.constraint_schema
             JOIN information_schema.constraint_column_usage ccu
                 ON ccu.constraint_name = tc.constraint_name AND ccu.constraint_schema = tc.constraint_schema
             JOIN information_schema.referential_constraints rc
                 ON rc.constraint_name = tc.constraint_name AND rc.constraint_schema = tc.constraint_schema
             WHERE tc.table_schema = current_schema() AND tc.table_name = ? AND tc.constraint_type = ?
             ORDER BY kcu.column_name',
            [$table, 'FOREIGN KEY'],
        );

        $foreignKeys = [];
        foreach ($rows as $row) {
            $foreignKeys[(string) $row['column_name']] = [(string) $row['foreign_table'], (string) $row['delete_rule']];
        }

        return $foreignKeys;
    }

    private function insertCancellation(string $id, string $seatId, string $actorId, string $cancelledAt, string $refundWindow): void
    {
        $this->db->executeStatement(
            'INSERT INTO registration_cancellation
                 (cancellation_id, registration_id, actor_id, cancelled_at, starts_at_at_cancellation, event_source_version, refund_window)
             VALUES (?, ?, ?, ?, ?, ?, ?)',
            [$id, $seatId, $actorId, $cancelledAt, '2026-12-10 18:00:00+00', 1, $refundWindow],
        );
    }

    private function seat(EntityManagerInterface $manager, string $seatId): Registration
    {
        $seat = $manager->find(Registration::class, $seatId);
        self::assertInstanceOf(Registration::class, $seat);

        return $seat;
    }

    private function migrateTo(string $version): CommandTester
    {
        $factory = DependencyFactory::fromConnection(
            new ConfigurationArray(['migrations_paths' => ['DoctrineMigrations' => self::$kernel->getProjectDir().'/migrations']]),
            new ExistingConnection($this->db),
        );
        $tester = new CommandTester(new MigrateCommand($factory));
        $status = $tester->execute(
            ['version' => $version],
            ['interactive' => false, 'verbosity' => OutputInterface::VERBOSITY_DEBUG],
        );
        self::assertSame(0, $status, $tester->getDisplay());

        return $tester;
    }
}
