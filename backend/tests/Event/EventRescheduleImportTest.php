<?php

declare(strict_types=1);

namespace App\Tests\Event;

use App\Event\Entity\EventReschedule;
use App\Event\ImportEvent;
use App\Event\Integration\Bitrix\BitrixEventSource;
use App\Event\SyncEvents;
use App\Tests\Registration\RegistrationFixtures;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\Types\Types;
use Doctrine\Migrations\Configuration\Connection\ExistingConnection;
use Doctrine\Migrations\Configuration\Migration\ConfigurationArray;
use Doctrine\Migrations\DependencyFactory;
use Doctrine\Migrations\Tools\Console\Command\MigrateCommand;
use Doctrine\ORM\EntityManagerInterface;
use DoctrineMigrations\Version20261129194932;
use DoctrineMigrations\Version20261129200715;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * Covers task 4.1 only: the stored facts of accepted start-time moves and their
 * import. Notification tasks, recipients, the lastReschedule HTTP projection and
 * the cancellation snapshot are later tasks.
 */
#[TestDox('Принятые переносы начала мероприятия')]
final class EventRescheduleImportTest extends KernelTestCase
{
    use RegistrationFixtures;

    private EntityManagerInterface $manager;
    private string $prefix;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->db = self::getContainer()->get(Connection::class);
        $this->manager = self::getContainer()->get(EntityManagerInterface::class);
        $this->prefix = 'reschedule-'.bin2hex(random_bytes(6));
    }

    protected function tearDown(): void
    {
        try {
            if ($this->db->isTransactionActive()) {
                $this->db->rollBack();
            }
            // Committed rows of the batch-rollback scenario; event_reschedule
            // rows are removed with their event by the foreign key.
            $this->db->executeStatement('DELETE FROM event_content WHERE source_id LIKE ?', [$this->prefix.'%']);
        } finally {
            $this->manager->clear();
            self::ensureKernelShutdown();
        }
    }

    #[TestDox('Два принятых переноса сохраняют два факта, повтор и правка только спикера не создают новый')]
    public function testTwoAcceptedMovesKeepBothFactsAndIgnoreRepeatAndContentOnlyChange(): void
    {
        $sourceId = $this->prefix.'-two-moves';
        $this->beginTransaction();

        self::assertSame(ImportEvent::APPLIED, $this->apply($sourceId, 1, ['startsAt' => '2026-12-15T18:00:00+03:00']));
        self::assertSame([], $this->facts($sourceId), 'Первый импорт не является переносом');

        self::assertSame(ImportEvent::APPLIED, $this->apply($sourceId, 2, ['startsAt' => '2026-12-16T19:00:00+03:00']));
        self::assertSame(ImportEvent::APPLIED, $this->apply($sourceId, 3, ['startsAt' => '2026-12-17T20:00:00+03:00']));
        self::assertSame([
            [2, '2026-12-15 15:00:00', '2026-12-16 16:00:00', 'Europe/Moscow', 'Europe/Moscow'],
            [3, '2026-12-16 16:00:00', '2026-12-17 17:00:00', 'Europe/Moscow', 'Europe/Moscow'],
        ], $this->facts($sourceId));

        // A repeated accepted version and a later snapshot changing only the
        // speaker while keeping the current start.
        self::assertSame(ImportEvent::STALE, $this->apply($sourceId, 2, ['startsAt' => '2026-12-20T19:00:00+03:00']));
        self::assertSame(ImportEvent::APPLIED, $this->apply($sourceId, 4, [
            'startsAt' => '2026-12-17T20:00:00+03:00',
            'speakers' => [[
                'sourceId' => 'spk-two-moves', 'sourceVersion' => 1, 'position' => 0,
                'name' => 'Анна', 'bioRu' => null, 'bioEn' => null, 'photoUrl' => null,
            ]],
        ]));
        self::assertSame(2, $this->factCount($sourceId), 'Повтор версии и правка спикера не создают перенос');

        // The latest accepted move is the row with the highest accepted version.
        self::assertSame(3, $this->db->fetchOne(
            'SELECT max(source_version) FROM event_reschedule WHERE event_id = ?',
            [$sourceId],
        ));
        self::assertSame('2026-12-17 17:00:00', $this->storedStartsAt($sourceId));
    }

    #[TestDox('Возврат к первоначальной дате сохраняет второй факт переноса')]
    public function testReturnToTheOriginalDateKeepsASecondFact(): void
    {
        $sourceId = $this->prefix.'-back-to-a';
        $this->beginTransaction();

        self::assertSame(ImportEvent::APPLIED, $this->apply($sourceId, 1, ['startsAt' => '2026-12-15T18:00:00+03:00']));
        self::assertSame(ImportEvent::APPLIED, $this->apply($sourceId, 2, ['startsAt' => '2026-12-16T19:00:00+03:00']));
        self::assertSame(ImportEvent::APPLIED, $this->apply($sourceId, 3, ['startsAt' => '2026-12-15T18:00:00+03:00']));

        self::assertSame([
            [2, '2026-12-15 15:00:00', '2026-12-16 16:00:00', 'Europe/Moscow', 'Europe/Moscow'],
            [3, '2026-12-16 16:00:00', '2026-12-15 15:00:00', 'Europe/Moscow', 'Europe/Moscow'],
        ], $this->facts($sourceId), 'A → B → A даёт два разных факта');
    }

    #[TestDox('Невалидная и устаревшая версия не создают перенос и не меняют событие')]
    public function testInvalidAndStaleSnapshotsCreateNoFact(): void
    {
        $sourceId = $this->prefix.'-invalid';
        $this->beginTransaction();

        self::assertSame(ImportEvent::APPLIED, $this->apply($sourceId, 1, ['startsAt' => '2026-12-15T18:00:00+03:00']));

        // A new version with an impossible date never reaches the write path.
        self::assertSame(ImportEvent::INVALID, $this->apply($sourceId, 2, ['startsAt' => '2026-02-30T10:00:00+03:00']));
        // A new version with broken nested content is invalid as well.
        self::assertSame(ImportEvent::INVALID, $this->apply($sourceId, 3, [
            'startsAt' => '2026-12-16T19:00:00+03:00', 'speakers' => [['invalid']],
        ]));
        self::assertSame(0, $this->factCount($sourceId), 'Невалидные снимки не оставляют переносов');
        self::assertSame('2026-12-15 15:00:00', $this->storedStartsAt($sourceId));
        self::assertSame(1, $this->db->fetchOne('SELECT source_version FROM event_content WHERE source_id = ?', [$sourceId]));

        // Stale and repeated versions are rejected before the comparison.
        self::assertSame(ImportEvent::STALE, $this->apply($sourceId, 1, ['startsAt' => '2026-12-21T09:00:00+03:00']));
        self::assertSame(ImportEvent::STALE, $this->apply($sourceId, 0, ['startsAt' => '2026-12-22T09:00:00+03:00']));
        self::assertSame(0, $this->factCount($sourceId));
        self::assertSame('2026-12-15 15:00:00', $this->storedStartsAt($sourceId));
    }

    #[TestDox('Тот же момент времени в другом представлении и правка только пояса не создают перенос')]
    public function testSameInstantAndTimezoneOnlyEditCreateNoFactAndKeepStoredTimezones(): void
    {
        $sourceId = $this->prefix.'-instant';
        $this->beginTransaction();

        // 18:00+03:00 and 16:00+01:00 are the same absolute moment.
        self::assertSame(ImportEvent::APPLIED, $this->apply($sourceId, 1, [
            'startsAt' => '2026-12-15T18:00:00+03:00', 'timezone' => 'Europe/Moscow',
        ]));
        self::assertSame(ImportEvent::APPLIED, $this->apply($sourceId, 2, [
            'startsAt' => '2026-12-15T16:00:00+01:00', 'timezone' => 'Europe/Berlin',
        ]));
        self::assertSame(0, $this->factCount($sourceId), 'Иное представление того же момента не является переносом');
        self::assertSame('2026-12-15 15:00:00', $this->storedStartsAt($sourceId));

        // A real move from Europe/Moscow to Asia/Yekaterinburg.
        self::assertSame(ImportEvent::APPLIED, $this->apply($sourceId, 3, [
            'startsAt' => '2026-12-15T21:00:00+05:00', 'timezone' => 'Asia/Yekaterinburg',
        ]));
        self::assertSame(
            [[3, '2026-12-15 15:00:00', '2026-12-15 16:00:00', 'Europe/Berlin', 'Asia/Yekaterinburg']],
            $this->facts($sourceId),
            'Оба пояса берутся из принятых снимков переноса',
        );

        // A later timezone-only edit must not rewrite the stored fact.
        self::assertSame(ImportEvent::APPLIED, $this->apply($sourceId, 4, [
            'startsAt' => '2026-12-15T16:00:00+00:00', 'timezone' => 'Europe/London',
        ]));
        self::assertSame(1, $this->factCount($sourceId));
        self::assertSame(
            [[3, '2026-12-15 15:00:00', '2026-12-15 16:00:00', 'Europe/Berlin', 'Asia/Yekaterinburg']],
            $this->facts($sourceId),
            'Правка только пояса не переписывает сохранённые пояса переноса',
        );
        self::assertSame('Europe/London', $this->db->fetchOne('SELECT timezone FROM event_content WHERE source_id = ?', [$sourceId]));
    }

    #[TestDox('Уникальность пары события и версии источника задана ORM и миграцией')]
    public function testOrmAndDatabaseEnforceUniqueEventAndSourceVersion(): void
    {
        $sourceId = $this->prefix.'-unique';
        $this->beginTransaction();

        self::assertSame(ImportEvent::APPLIED, $this->apply($sourceId, 1, ['startsAt' => '2026-12-15T18:00:00+03:00']));
        self::assertSame(ImportEvent::APPLIED, $this->apply($sourceId, 2, ['startsAt' => '2026-12-16T19:00:00+03:00']));
        self::assertSame(1, $this->factCount($sourceId));

        $metadata = $this->manager->getClassMetadata(EventReschedule::class);
        self::assertSame('event_reschedule', $metadata->getTableName());
        self::assertSame(['event_id', 'source_version'], $metadata->table['uniqueConstraints']['uniq_event_reschedule_version']['columns']);
        self::assertSame('bigint_int', $metadata->getFieldMapping('sourceVersion')->type, 'sourceVersion — целое, а не UUID или время');
        self::assertSame(Types::DATETIMETZ_IMMUTABLE, $metadata->getTypeOfField('oldStartsAt'));
        self::assertSame(Types::DATETIMETZ_IMMUTABLE, $metadata->getTypeOfField('newStartsAt'));
        self::assertStringContainsString('UNIQUE', (string) $this->db->fetchOne(
            'SELECT indexdef FROM pg_indexes WHERE schemaname = current_schema() AND tablename = ? AND indexname = ?',
            ['event_reschedule', 'uniq_event_reschedule_version'],
        ));
        self::assertSame('bigint', $this->db->fetchOne(
            'SELECT data_type FROM information_schema.columns
             WHERE table_schema = current_schema() AND table_name = ? AND column_name = ?',
            ['event_reschedule', 'source_version'],
        ));

        $fact = $this->facts($sourceId)[0];
        $this->db->executeStatement('SAVEPOINT duplicate_fact');
        try {
            $this->db->executeStatement(
                'INSERT INTO event_reschedule
                     (reschedule_id, event_id, source_version, old_starts_at, new_starts_at, old_timezone, new_timezone)
                 VALUES (gen_random_uuid(), ?, ?, ?, ?, ?, ?)',
                [$sourceId, $fact[0], '2026-12-18 15:00:00+00', '2026-12-19 15:00:00+00', 'Europe/Moscow', 'Europe/Moscow'],
            );
            self::fail('Вторая запись переноса для пары событие/версия должна нарушать уникальность');
        } catch (UniqueConstraintViolationException) {
            self::addToAssertionCount(1);
        } finally {
            $this->db->executeStatement('ROLLBACK TO SAVEPOINT duplicate_fact');
        }
    }

    #[TestDox('Откат пачки импорта откатывает и сохранённые переносы')]
    public function testBatchRollbackDiscardsEveryRescheduleOfTheBatch(): void
    {
        $movingId = $this->prefix.'-batch-moving';
        $failingId = $this->prefix.'-batch-failing';

        // One service instance: after a failed flush it rebuilds its own unit of
        // work on the same connection, so it is reusable for the next import.
        $service = $this->service([
            // A committed baseline without any reschedule.
            [
                $this->snapshot($movingId, 1, ['startsAt' => '2026-12-15T18:00:00+03:00']),
                $this->snapshot($failingId, 1, ['startsAt' => '2026-12-15T18:00:00+03:00']),
            ],
            // The batch moves the first event and fails on the second one.
            [
                $this->snapshot($movingId, 2, ['startsAt' => '2026-12-18T20:00:00+03:00']),
                $this->snapshot($failingId, 2, ['speakers' => [[
                    'sourceId' => 'spk-batch-failing', 'sourceVersion' => 1, 'position' => 0,
                    'name' => str_repeat('x', 200), 'bioRu' => null, 'bioEn' => null, 'photoUrl' => null,
                ]]]),
            ],
            // The same move in the next, successful import.
            [
                $this->snapshot($movingId, 2, ['startsAt' => '2026-12-18T20:00:00+03:00']),
            ],
        ]);
        self::assertSame(2, $service->sync()->applied);

        // The narrowing temporary speaker table rejects the long speaker name
        // after the reschedule of the first event is already pending.
        $this->db->executeStatement('CREATE TEMP TABLE speaker (LIKE public.speaker INCLUDING ALL, CHECK (length(name) <= 16))');
        try {
            $service->sync();
            self::fail('Снимок со слишком длинным именем спикера должен ломать flush');
        } catch (\Doctrine\DBAL\Exception\DriverException) {
            self::addToAssertionCount(1);
        } finally {
            $this->db->executeStatement('DROP TABLE pg_temp.speaker');
        }

        self::assertFalse($this->db->isTransactionActive(), 'Импорт не оставляет открытую транзакцию');
        self::assertSame(0, $this->factCount($movingId), 'Откат пачки не оставляет переноса');
        self::assertSame('2026-12-15 15:00:00', $this->storedStartsAt($movingId));
        self::assertSame(1, $this->db->fetchOne('SELECT source_version FROM event_content WHERE source_id = ?', [$movingId]));

        // The same move is accepted by the next, successful import.
        self::assertSame(1, $service->sync()->applied);
        self::assertSame(
            [[2, '2026-12-15 15:00:00', '2026-12-18 17:00:00', 'Europe/Moscow', 'Europe/Moscow']],
            $this->facts($movingId),
        );
    }

    #[TestDox('Расширяющая миграция создаёт переносы, сохраняет события и не выдумывает историю')]
    public function testMigrationKeepsImportedEventsAndBackfillsNoReschedules(): void
    {
        $schema = 'reschedule_migration_'.bin2hex(random_bytes(8));
        $this->db->beginTransaction();

        try {
            $this->db->executeStatement('CREATE SCHEMA '.$schema);
            $this->db->executeStatement('SET LOCAL search_path TO '.$schema);

            // An event imported by the previous release.
            $this->migrateTo(Version20261129194932::class);
            $sourceId = 'reschedule-migration-'.bin2hex(random_bytes(4));
            $this->seedEvent($sourceId, [
                'startsAt' => '2026-12-10 18:00:00+00',
                'priceAmountMinor' => 250000,
                'priceCurrency' => 'EUR',
            ]);
            $eventBefore = $this->db->fetchAssociative('SELECT * FROM event_content WHERE source_id = ?', [$sourceId]);
            $translationBefore = $this->db->fetchAllAssociative(
                'SELECT * FROM event_translation WHERE event_id = ? ORDER BY locale',
                [$sourceId],
            );

            $this->migrateTo(Version20261129200715::class);

            self::assertSame($eventBefore, $this->db->fetchAssociative('SELECT * FROM event_content WHERE source_id = ?', [$sourceId]), 'Существующее событие не меняется');
            self::assertSame($translationBefore, $this->db->fetchAllAssociative(
                'SELECT * FROM event_translation WHERE event_id = ? ORDER BY locale',
                [$sourceId],
            ), 'Существующие переводы не меняются');
            self::assertSame(0, $this->factCount($sourceId), 'Миграция не выдумывает переносы для ранее импортированного события');

            self::assertSame([
                'event_id' => 'character varying',
                'new_starts_at' => 'timestamp with time zone',
                'new_timezone' => 'character varying',
                'old_starts_at' => 'timestamp with time zone',
                'old_timezone' => 'character varying',
                'reschedule_id' => 'uuid',
                'source_version' => 'bigint',
            ], $this->columnTypes('event_reschedule'));
            self::assertStringContainsString('UNIQUE', (string) $this->db->fetchOne(
                'SELECT indexdef FROM pg_indexes WHERE schemaname = ? AND tablename = ? AND indexname = ?',
                [$schema, 'event_reschedule', 'uniq_event_reschedule_version'],
            ));
            self::assertSame(
                [['event_id', 'event_content', 'CASCADE']],
                $this->foreignKeys('event_reschedule'),
                'Перенос принадлежит событию и удаляется вместе с ним',
            );
        } finally {
            if ($this->db->isTransactionActive()) {
                $this->db->rollBack();
            }
        }
    }

    private function beginTransaction(): void
    {
        $this->db->beginTransaction();
    }

    /** @param array<string, mixed> $overrides */
    private function apply(string $sourceId, int $version, array $overrides = []): string
    {
        if (!$this->db->isTransactionActive()) {
            $this->db->beginTransaction();
        }

        $result = (new ImportEvent($this->manager))->apply($this->snapshot($sourceId, $version, $overrides));
        $this->manager->flush();
        $this->manager->clear();

        return $result;
    }

    /**
     * @param array<string, mixed> $overrides
     *
     * @return array<string, mixed>
     */
    private function snapshot(string $sourceId, int $version, array $overrides = []): array
    {
        return array_replace([
            'sourceId' => $sourceId,
            'sourceVersion' => $version,
            'published' => true,
            'startsAt' => '2026-12-15T18:00:00+03:00',
            'timezone' => 'Europe/Moscow',
            'capacity' => 100,
            'format' => '',
            'cityCode' => '',
            'topicCode' => '',
            'priceAmountMinor' => null,
            'priceCurrency' => null,
            'registrationOpensAt' => null,
            'organizerId' => null,
            'coverImageUrl' => null,
            'translations' => [
                'ru' => ['title' => 'Перенос', 'description' => '', 'programme' => null],
            ],
            'venue' => null,
            'speakers' => [],
        ], $overrides);
    }

    /** @param list<list<array<string, mixed>>> $payloads one payload per fetch */
    private function service(array $payloads): SyncEvents
    {
        $client = new MockHttpClient(static function () use (&$payloads): MockResponse {
            self::assertNotEmpty($payloads);

            return new MockResponse(json_encode(['schemaVersion' => 2, 'items' => array_shift($payloads)], JSON_THROW_ON_ERROR));
        });

        return new SyncEvents(
            new BitrixEventSource($client, 'https://bitrix.example.test/events', 'integration-secret'),
            new ImportEvent($this->manager),
            $this->manager,
        );
    }

    /** @return list<array<int, string>> */
    private function facts(string $sourceId): array
    {
        return array_map(
            static fn (array $row): array => [(int) $row['source_version'], ...array_values(array_slice($row, 1))],
            $this->db->fetchAllAssociative(
                "SELECT source_version,
                        to_char(old_starts_at AT TIME ZONE 'UTC', 'YYYY-MM-DD HH24:MI:SS') AS old_starts_at,
                        to_char(new_starts_at AT TIME ZONE 'UTC', 'YYYY-MM-DD HH24:MI:SS') AS new_starts_at,
                        old_timezone, new_timezone
                 FROM event_reschedule WHERE event_id = ? ORDER BY source_version",
                [$sourceId],
            ),
        );
    }

    private function factCount(string $sourceId): int
    {
        return (int) $this->db->fetchOne('SELECT count(*) FROM event_reschedule WHERE event_id = ?', [$sourceId]);
    }

    private function storedStartsAt(string $sourceId): string
    {
        return (string) $this->db->fetchOne(
            "SELECT to_char(starts_at AT TIME ZONE 'UTC', 'YYYY-MM-DD HH24:MI:SS') FROM event_content WHERE source_id = ?",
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

    /** @return list<array{0: string, 1: string, 2: string}> */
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

        return array_map(
            static fn (array $row): array => [(string) $row['column_name'], (string) $row['foreign_table'], (string) $row['delete_rule']],
            $rows,
        );
    }

    private function migrateTo(string $version): void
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
    }
}
