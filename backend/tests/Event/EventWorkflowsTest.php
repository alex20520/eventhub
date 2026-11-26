<?php

declare(strict_types=1);

namespace App\Tests\Event;

use App\Command\SyncEventsCommand;
use App\Event\Entity\Event;
use App\Event\GetEvent;
use App\Event\ImportEvent;
use App\Event\Integration\Bitrix\BitrixEventSource;
use App\Event\Repository\EventRepository;
use App\Event\SyncEvents;
use App\Identity\Repository\OrganizerAssignmentRepository;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

#[TestDox('Сценарии импорта мероприятий через ORM и PostgreSQL')]
final class EventWorkflowsTest extends KernelTestCase
{
    private Connection $connection;
    private GetEvent $getEvent;
    private EntityManagerInterface $manager;
    private string $sourceId;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->connection = self::getContainer()->get(Connection::class);
        $this->getEvent = self::getContainer()->get(GetEvent::class);
        $this->manager = self::getContainer()->get(EntityManagerInterface::class);
        $this->sourceId = 'test-sync-'.bin2hex(random_bytes(8));
        // The whole test runs in one transaction rolled back in tearDown, so the
        // shared test database stays clean between runs.
        $this->connection->beginTransaction();
    }

    protected function tearDown(): void
    {
        try {
            if (isset($this->connection) && $this->connection->isTransactionActive()) {
                $this->connection->rollBack();
            }
        } finally {
            $this->manager->clear();
            parent::tearDown();
        }
    }

    #[TestDox('Импорт сохраняет полное содержимое, а новая версия обновляет событие по sourceId')]
    public function testImportAndReadPreserveContentAndUpdateBySourceId(): void
    {
        self::assertNull($this->getEvent->get($this->sourceId));

        $result = $this->sync([$this->event()])->sync();
        self::assertSame(1, $result->total());
        self::assertSame(1, $result->applied);

        $event = $this->getEvent->get($this->sourceId);
        self::assertNotNull($event);
        self::assertSame($this->sourceId, $event->sourceId);
        self::assertSame(1, $event->sourceVersion);
        self::assertTrue($event->published);
        self::assertSame('Meetup', $event->translations['ru']->title);
        self::assertSame('', $event->translations['ru']->description);
        self::assertSame('Updated EN title', $event->translations['en']->title);
        self::assertNull($event->translations['en']->programme);
        self::assertSame(strtotime('2026-12-15T18:00:00+03:00'), $event->startsAt->getTimestamp());
        self::assertSame('Europe/Moscow', $event->timezone);
        self::assertSame(100, $event->capacity);
        self::assertSame('online', $event->format);
        self::assertSame(9900, $event->priceAmountMinor);
        self::assertSame('RUB', $event->priceCurrency);
        self::assertNotNull($event->registrationOpensAt);
        self::assertNotNull($event->venue);
        self::assertSame('Main hall', $event->venue->name);
        self::assertCount(1, $event->speakers);
        self::assertSame(0, $event->speakers[0]->position);
        self::assertSame('Anna Speaker', $event->speakers[0]->speaker->name);

        // A newer version updates the same row.
        $result = $this->sync([$this->event(['sourceVersion' => 2, 'translations.ru.title' => 'Updated', 'capacity' => 80])])->sync();
        self::assertSame(1, $result->applied);
        self::assertSame('Updated', $this->getEvent->get($this->sourceId)?->translations['ru']->title);
        self::assertSame(80, $this->getEvent->get($this->sourceId)?->capacity);

        // A repeated version is stale and leaves the projection untouched.
        $result = $this->sync([$this->event(['sourceVersion' => 2, 'translations.ru.title' => 'Ignored'])])->sync();
        self::assertSame(1, $result->stale);
        self::assertSame('Updated', $this->getEvent->get($this->sourceId)?->translations['ru']->title);
    }

    #[TestDox('Уменьшение вместимости сохраняет занятые места; исправление источника снимает конфликт')]
    public function testCapacityConflictFromImportPreservesSeatsAndRecoversFromSourceCorrection(): void
    {
        $schedule = ['startsAt' => (new \DateTimeImmutable('+1 day'))->format(\DateTimeInterface::ATOM), 'registrationOpensAt' => null];
        $this->sync([$this->event(['capacity' => 2] + $schedule)])->sync();
        $email = 'import-author-'.bin2hex(random_bytes(6)).'@example.org';
        $author = $this->connection->fetchOne('INSERT INTO identity_user(id, normalized_email) VALUES(gen_random_uuid(), ?) RETURNING id', [$email]);
        $create = self::getContainer()->get(\App\Registration\CreateRegistration::class);
        $create->create($author, $email, $this->sourceId, [
            new \App\Registration\SeatParticipant('One', 'one@example.org'),
            new \App\Registration\SeatParticipant('Two', 'two@example.org'),
        ], null);
        $this->sync([$this->event(['sourceVersion' => 2, 'capacity' => 1] + $schedule)])->sync();
        self::assertSame('sync_conflict', $this->connection->fetchOne('SELECT sync_status FROM event_content WHERE source_id = ?', [$this->sourceId]));
        self::assertSame(0, $this->getEvent->get($this->sourceId)->availability->availableSeats);
        self::assertSame(2, (int) $this->connection->fetchOne('SELECT count(*) FROM registration WHERE event_id = ?', [$this->sourceId]));
        $this->sync([$this->event(['sourceVersion' => 3, 'capacity' => 3] + $schedule)])->sync();
        self::assertSame('synced', $this->connection->fetchOne('SELECT sync_status FROM event_content WHERE source_id = ?', [$this->sourceId]));
        self::assertSame(1, $this->getEvent->get($this->sourceId)->availability->availableSeats);
        self::assertCount(1, $create->create($author, $email, $this->sourceId, [new \App\Registration\SeatParticipant('Three', 'three@example.org')], null)->seats);
    }

    #[TestDox('Изменение названия после истечения резервов не снимает конфликт вместимости')]
    public function testTitleUpdateDoesNotResolveCapacityConflictAfterHoldsExpire(): void
    {
        $schedule = ['startsAt' => (new \DateTimeImmutable('+1 day'))->format(\DateTimeInterface::ATOM), 'registrationOpensAt' => null];
        $this->sync([$this->event(['capacity' => 2] + $schedule)])->sync();
        $email = $this->sourceId.'@example.org';
        $author = $this->connection->fetchOne('INSERT INTO identity_user(id, normalized_email) VALUES(gen_random_uuid(), ?) RETURNING id', [$email]);
        $create = self::getContainer()->get(\App\Registration\CreateRegistration::class);
        $create->create($author, $email, $this->sourceId, [
            new \App\Registration\SeatParticipant('One', 'one@example.org'),
            new \App\Registration\SeatParticipant('Two', 'two@example.org'),
        ], null);
        $this->sync([$this->event(['sourceVersion' => 2, 'capacity' => 1] + $schedule)])->sync();
        self::assertSame('capacity_conflict', $this->getEvent->get($this->sourceId)->availability->reason);

        $this->connection->executeStatement(
            "UPDATE registration SET hold_created_at = now() - interval '16 minutes', hold_expires_at = now() - interval '1 minute' WHERE event_id = ?",
            [$this->sourceId],
        );
        $this->sync([$this->event(['sourceVersion' => 3, 'capacity' => 1, 'translations.ru.title' => 'Новое название'] + $schedule)])->sync();
        $event = $this->getEvent->get($this->sourceId);
        self::assertSame('Новое название', $event->translations['ru']->title);
        self::assertSame('capacity_conflict', $event->availability->reason);
        self::assertSame(0, $event->availability->availableSeats);

        $this->sync([$this->event(['sourceVersion' => 4, 'capacity' => 2] + $schedule)])->sync();
        self::assertTrue($this->getEvent->get($this->sourceId)->availability->canRegister);
    }

    #[TestDox('Сбой импорта откатывает только свой уровень: внешняя транзакция вызывающего сохраняется')]
    public function testImportFailureKeepsCallerTransactionActive(): void
    {
        $goodId = $this->sourceId.'-good';
        $this->sync([$this->event(['sourceId' => $goodId])])->sync();

        $service = $this->syncProvider([
            fn (): array => [
                $this->event(['sourceId' => $goodId, 'sourceVersion' => 2]),
                $this->event(['sourceVersion' => 3, 'speakers' => [[
                    'sourceId' => 'spk-fail', 'sourceVersion' => 1, 'position' => 0,
                    'name' => str_repeat('x', 200), 'bioRu' => null, 'bioEn' => null, 'photoUrl' => null,
                ]]]),
            ],
            fn (): array => [
                $this->event(['sourceId' => $goodId, 'sourceVersion' => 4]),
            ],
        ]);

        // A real database error at flush time: the name passes validation but
        // does not fit the temporarily narrowed column.
        $this->connection->executeStatement('CREATE TEMP TABLE speaker (LIKE public.speaker INCLUDING ALL, CHECK (length(name) <= 16))');
        try {
            $service->sync();
            self::fail('Expected the oversized speaker name to fail the flush');
        } catch (\Doctrine\DBAL\Exception\DriverException $exception) {
            self::assertSame('23514', $exception->getSQLState());
            // The import error is propagated; the caller transaction survives.
        } finally {
            $this->connection->executeStatement('DROP TABLE pg_temp.speaker');
        }

        // The outer test transaction is still active and usable: data written
        // before the failed batch is intact, the failed batch left no rows.
        self::assertTrue($this->connection->isTransactionActive());
        $this->manager->clear();
        self::assertSame(1, (int) $this->connection->fetchOne('SELECT source_version FROM event_content WHERE source_id = ?', [$goodId]));
        self::assertFalse($this->connection->fetchOne('SELECT 1 FROM event_content WHERE source_id = ?', [$this->sourceId]));

        // The next import in the same process succeeds on the same service.
        $result = $service->sync();
        self::assertSame(1, $result->applied);
        self::assertSame(4, (int) $this->connection->fetchOne('SELECT source_version FROM event_content WHERE source_id = ?', [$goodId]));
    }

    #[TestDox('Невалидный снимок не блокирует валидные: его считают invalid и сохраняют прежний контент')]
    public function testInvalidSnapshotDoesNotBlockValidOnes(): void
    {
        $validId = $this->sourceId.'-valid';
        $invalidId = $this->sourceId.'-invalid';

        $result = $this->sync([
            $this->event(['sourceId' => $validId]),
            $this->event(['sourceId' => $invalidId, 'capacity' => -1]),
        ])->sync();

        self::assertSame(2, $result->total());
        self::assertSame(1, $result->applied);
        self::assertSame(1, $result->invalid);
        self::assertNotNull($this->getEvent->get($validId));
        self::assertNull($this->getEvent->get($invalidId));

        // The same event can be imported once a valid snapshot arrives.
        $result = $this->sync([$this->event(['sourceId' => $invalidId])])->sync();
        self::assertSame(1, $result->applied);
        self::assertNotNull($this->getEvent->get($invalidId));
    }

    #[TestDox('Просроченная версия не меняет текущее содержимое события')]
    public function testStaleVersionKeepsCurrentContent(): void
    {
        $this->sync([$this->event(['sourceVersion' => 5, 'translations.ru.title' => 'Fresh'])])->sync();

        $result = $this->sync([$this->event(['sourceVersion' => 4, 'translations.ru.title' => 'Old', 'capacity' => 1])])->sync();
        self::assertSame(1, $result->stale);
        self::assertSame(0, $result->applied);

        $event = $this->getEvent->get($this->sourceId);
        self::assertSame('Fresh', $event?->translations['ru']->title);
        self::assertSame(100, $event?->capacity);
    }

    #[TestDox('Невалидная новая версия сохраняет диагностику, не трогая содержимое; валидная снимает её')]
    public function testInvalidNewerVersionStoresDiagnosticOnTheRow(): void
    {
        $this->sync([$this->event()])->sync();

        $invalid = $this->event(['sourceVersion' => 2, 'capacity' => -5]);
        $result = $this->sync([$invalid])->sync();
        self::assertSame(1, $result->invalid);

        $entity = $this->manager->find(Event::class, $this->sourceId);
        self::assertNotNull($entity);
        self::assertSame(2, $entity->getLastInvalidVersion());
        self::assertStringContainsString('capacity', $entity->getLastError());
        self::assertSame('Meetup', $this->getEvent->get($this->sourceId)?->translations['ru']->title);

        $result = $this->sync([$this->event(['sourceVersion' => 3])])->sync();
        self::assertSame(1, $result->applied);
        $entity = $this->manager->find(Event::class, $this->sourceId);
        self::assertNull($entity?->getLastError());
        self::assertNull($entity?->getLastInvalidVersion());
    }

    #[TestDox('Версии новых общих спикеров и площадок обновляются внутри одного пакета импорта')]
    public function testNewSharedObjectsAdvanceWithinOneBatch(): void
    {
        $first = $this->event(['sourceId' => $this->sourceId.'a', 'speakers.0.sourceId' => $this->sourceId, 'venue.sourceId' => $this->sourceId]);
        $second = $first;
        $second['sourceId'] = $this->sourceId.'b';
        $second['speakers'][0]['sourceVersion'] = 2;
        $second['venue']['sourceVersion'] = 3;
        self::assertSame(2, $this->sync([$first, $second])->sync()->applied);
        $this->manager->clear();
        $event = $this->getEvent->get($first['sourceId']);
        self::assertSame(2, $event->speakers[0]->speaker->sourceVersion);
        self::assertSame(3, $event->venue->sourceVersion);
    }

    #[TestDox('Общий объект хранит собственную версию: старый снимок в другом событии его не откатывает')]
    public function testSharedSpeakerKeepsItsOwnNewerVersion(): void
    {
        $firstId = $this->sourceId.'-first';
        $secondId = $this->sourceId.'-second';

        // First event brings the speaker at version 2.
        $this->sync([$this->event(['sourceId' => $firstId, 'speakers.0.sourceVersion' => 2, 'speakers.0.name' => 'Anna Updated'])])->sync();
        // Second event references the same speaker with an older version 1.
        $this->sync([$this->event(['sourceId' => $secondId, 'speakers.0.sourceVersion' => 1, 'speakers.0.name' => 'Anna Old'])])->sync();

        $speaker = $this->manager->find(\App\Event\Entity\Speaker::class, 'spk-shared');
        self::assertNotNull($speaker);
        self::assertSame(2, $speaker->getSourceVersion());
        self::assertSame('Anna Updated', $speaker->getName());

        // Both events link to the same stored row.
        self::assertCount(1, $this->getEvent->get($firstId)?->speakers);
        self::assertCount(1, $this->getEvent->get($secondId)?->speakers);
    }

    #[TestDox('Повторяющийся sourceId внутри набора создаёт одну запись с последними данными')]
    public function testRepeatedSourceIdInOneBatchUsesTheLastContent(): void
    {
        $result = $this->sync([
            $this->event(['sourceVersion' => 1, 'translations.ru.title' => 'First']),
            $this->event(['sourceVersion' => 2, 'translations.ru.title' => 'Last']),
        ])->sync();

        self::assertSame(1, $result->total());
        self::assertSame('Last', $this->getEvent->get($this->sourceId)?->translations['ru']->title);
        self::assertSame(1, self::getContainer()->get(EventRepository::class)->count(['sourceId' => $this->sourceId]));
    }

    #[TestDox('Дубли sourceId в пакете: побеждает наибольшая версия независимо от порядка')]
    public function testDuplicateSourceIdKeepsTheHighestVersionInEitherOrder(): void
    {
        // [7, 6]: the higher version wins although it comes first.
        $result = $this->sync([
            $this->event(['sourceVersion' => 7, 'translations.ru.title' => 'V7']),
            $this->event(['sourceVersion' => 6, 'translations.ru.title' => 'V6']),
        ])->sync();
        self::assertSame(1, $result->total());
        self::assertSame(1, $result->applied);
        self::assertSame('V7', $this->getEvent->get($this->sourceId)?->translations['ru']->title);
        self::assertSame(7, $this->getEvent->get($this->sourceId)?->sourceVersion);

        // [6, 7]: the same rule in the reverse order.
        $this->sourceId = $this->sourceId.'-reversed';
        $result = $this->sync([
            $this->event(['sourceVersion' => 6, 'translations.ru.title' => 'V6']),
            $this->event(['sourceVersion' => 7, 'translations.ru.title' => 'V7']),
        ])->sync();
        self::assertSame(1, $result->applied);
        self::assertSame('V7', $this->getEvent->get($this->sourceId)?->translations['ru']->title);

        // An exact duplicate (same version twice) is imported once.
        $this->sourceId = $this->sourceId.'-exact';
        $result = $this->sync([
            $this->event(['sourceVersion' => 3, 'translations.ru.title' => 'A']),
            $this->event(['sourceVersion' => 3, 'translations.ru.title' => 'B']),
        ])->sync();
        self::assertSame(1, $result->total());
        self::assertSame(1, $result->applied);
        self::assertSame(1, self::getContainer()->get(EventRepository::class)->count(['sourceId' => $this->sourceId]));
    }

    #[TestDox('Ошибочный дубль не блокирует соседний валидный снимок и сам считается invalid')]
    public function testInvalidDuplicateDoesNotBlockNeighboringValidSnapshot(): void
    {
        $neighborId = $this->sourceId.'-neighbor';
        // The package carries a valid v1 and an invalid v2 of the same event:
        // deduplication keeps v2 (the highest), so the event is counted invalid,
        // while the neighboring event imports normally.
        $result = $this->sync([
            $this->event(['sourceVersion' => 1, 'translations.ru.title' => 'Valid old']),
            $this->event(['sourceVersion' => 2, 'capacity' => -1]),
            $this->event(['sourceId' => $neighborId, 'sourceVersion' => 1, 'translations.ru.title' => 'Neighbor']),
        ])->sync();

        self::assertSame(2, $result->total());
        self::assertSame(1, $result->applied);
        self::assertSame(1, $result->invalid);
        self::assertNull($this->getEvent->get($this->sourceId));
        self::assertSame('Neighbor', $this->getEvent->get($neighborId)?->translations['ru']->title);
    }

    #[TestDox('Перестановка и замена спикеров на занятых позициях без конфликта UNIQUE')]
    public function testSpeakerReorderAndReplacementWithoutUniqueConflict(): void
    {
        $withSpeakers = function (int $version, array $first, array $second): array {
            $first['position'] = 0;
            $second['position'] = 1;

            return $this->event([
                'sourceVersion' => $version,
                'speakers' => [$first, $second],
            ]);
        };
        $speaker = static fn (string $id, string $name): array => [
            'sourceId' => $id,
            'sourceVersion' => 1,
            'position' => null, // filled by withSpeakers()
            'name' => $name,
            'bioRu' => null,
            'bioEn' => null,
            'photoUrl' => null,
        ];
        $anna = $speaker('spk-anna', 'Anna');
        $dmitry = $speaker('spk-dmitry', 'Dmitry');
        $irina = $speaker('spk-irina', 'Irina');

        // Initial order [A, B].
        $this->sync([$withSpeakers(1, $anna, $dmitry)])->sync();

        // Reorder to [B, A]: both positions are occupied by the old rows.
        $result = $this->sync([$withSpeakers(2, $dmitry, $anna)])->sync();
        self::assertSame(1, $result->applied);
        self::assertSame(['spk-dmitry' => 0, 'spk-anna' => 1], $this->speakerPositionsFromDatabase());

        // Replacement on an occupied position: Irina takes Dmitry's slot.
        $result = $this->sync([$withSpeakers(3, $irina, $anna)])->sync();
        self::assertSame(1, $result->applied);
        self::assertSame(['spk-irina' => 0, 'spk-anna' => 1], $this->speakerPositionsFromDatabase());

        // The unique constraint still holds in the stored rows.
        $duplicates = $this->connection->fetchOne(
            'SELECT COUNT(*) FROM (SELECT position FROM event_speaker WHERE event_id = ? GROUP BY position HAVING COUNT(*) > 1) d',
            [$this->sourceId],
        );
        self::assertSame(0, (int) $duplicates);
    }

    /** Re-reads the stored speaker links from PostgreSQL with a cleared manager. */
    private function speakerPositionsFromDatabase(): array
    {
        $this->manager->clear();
        $rows = $this->connection->fetchAllAssociative(
            'SELECT es.speaker_id, es.position FROM event_speaker es WHERE es.event_id = ?',
            [$this->sourceId],
        );
        $positions = [];
        foreach ($rows as $row) {
            $positions[$row['speaker_id']] = (int) $row['position'];
        }

        return $positions;
    }

    #[TestDox('Назначение организатора: повтор сохраняет, смена заменяет, отсутствие снимает — строка в БД')]
    public function testOrganizerAssignmentRepeatChangeAndRemoval(): void
    {
        // Import creates the assignment; it survives a re-read from the database.
        $this->sync([$this->event(['organizerId' => '42'])])->sync();
        self::assertSame('42', $this->readOrganizerFromDatabase());

        // Repeat with the same organizer: the projection stays untouched.
        $result = $this->sync([$this->event(['sourceVersion' => 2, 'organizerId' => '42'])])->sync();
        self::assertSame(1, $result->applied);
        self::assertSame('42', $this->readOrganizerFromDatabase());

        // Change: the new organizer replaces the previous one.
        $this->sync([$this->event(['sourceVersion' => 3, 'organizerId' => '77'])])->sync();
        self::assertSame('77', $this->readOrganizerFromDatabase());

        // Removal: a snapshot without an organizer deletes the assignment.
        $this->sync([$this->event(['sourceVersion' => 4])])->sync();
        self::assertNull($this->readOrganizerFromDatabase());
    }

    #[TestDox('Старая версия снимка не откатывает более новое назначение организатора')]
    public function testStaleVersionKeepsNewerOrganizerAssignment(): void
    {
        $this->sync([$this->event(['sourceVersion' => 2, 'organizerId' => '42'])])->sync();

        $result = $this->sync([$this->event(['sourceVersion' => 1, 'organizerId' => '77'])])->sync();
        self::assertSame(1, $result->stale);
        self::assertSame('42', $this->readOrganizerFromDatabase());
    }

    #[TestDox('Неподдерживаемая версия ответа Битрикса отклоняется исключением')]
    public function testUnsupportedSourceEnvelopeIsRejected(): void
    {
        $this->expectException(\UnexpectedValueException::class);
        $this->service(new MockHttpClient(new MockResponse('{"schemaVersion":1,"items":[]}')))->sync();
    }

    #[TestDox('Пустой валидный ответ версии 2 импортирует ноль событий')]
    public function testEmptyBatchReportsZero(): void
    {
        $result = $this->service(new MockHttpClient(new MockResponse('{"schemaVersion":2,"items":[]}')))->sync();
        self::assertSame(0, $result->total());
    }

    #[TestDox('Команда импорта возвращает код 0, счётчики и сохраняет контент')]
    public function testCommandReportsImportedCount(): void
    {
        $tester = new CommandTester(new SyncEventsCommand($this->sync([$this->event()])));

        self::assertSame(Command::SUCCESS, $tester->execute([]));
        self::assertStringContainsString('Imported events: 1 (applied: 1, stale: 0, invalid: 0)', $tester->getDisplay());
        self::assertSame('Meetup', $this->getEvent->get($this->sourceId)?->translations['ru']->title);
    }

    #[TestDox('При HTTP 500 источника команда возвращает код 1 без утечки тела ответа и секрета')]
    public function testCommandReportsSourceFailureWithoutLeakingDetails(): void
    {
        $client = new MockHttpClient(new MockResponse('private source response', ['http_code' => 500]));
        $tester = new CommandTester(new SyncEventsCommand($this->service($client)));

        self::assertSame(Command::FAILURE, $tester->execute([]));
        self::assertStringContainsString('Previous content preserved', $tester->getDisplay());
        self::assertStringNotContainsString('private source response', $tester->getDisplay());
        self::assertStringNotContainsString('integration-secret', $tester->getDisplay());
        self::assertNull($this->getEvent->get($this->sourceId));
    }

    /** @param array<string, mixed> $overrides dot-notation overrides */
    private function event(array $overrides = []): array
    {
        $item = [
            'sourceId' => $this->sourceId,
            'sourceVersion' => 1,
            'published' => true,
            'startsAt' => '2026-12-15T18:00:00+03:00',
            'timezone' => 'Europe/Moscow',
            'capacity' => 100,
            'format' => 'online',
            'cityCode' => '',
            'topicCode' => 'tech',
            'priceAmountMinor' => 9900,
            'priceCurrency' => 'RUB',
            'registrationOpensAt' => '2026-12-01T10:00:00+03:00',
            'organizerId' => null,
            'coverImageUrl' => null,
            'translations' => [
                'ru' => ['title' => 'Meetup', 'description' => '', 'programme' => null],
                'en' => ['title' => 'Updated EN title', 'description' => null, 'programme' => null],
            ],
            'venue' => [
                'sourceId' => 'ven-main',
                'sourceVersion' => 1,
                'name' => 'Main hall',
                'cityCode' => 'msk',
                'address' => null,
                'timezone' => 'Europe/Moscow',
            ],
            'speakers' => [[
                'sourceId' => 'spk-shared',
                'sourceVersion' => 1,
                'position' => 0,
                'name' => 'Anna Speaker',
                'bioRu' => null,
                'bioEn' => null,
                'photoUrl' => null,
            ]],
        ];

        foreach ($overrides as $path => $value) {
            $segments = explode('.', $path);
            $cursor = &$item;
            foreach ($segments as $index => $segment) {
                if ($index === count($segments) - 1) {
                    $cursor[$segment] = $value;

                    break;
                }
                $cursor = &$cursor[$segment];
            }
        }

        return $item;
    }

    /** Re-reads the assignment from PostgreSQL through a cleared manager. */
    private function readOrganizerFromDatabase(): ?string
    {
        $this->manager->clear();

        return self::getContainer()->get(OrganizerAssignmentRepository::class)
            ->findByEventId($this->sourceId)?->getOrganizerSourceId();
    }

    private function sync(array $items): SyncEvents
    {
        return $this->syncProvider([fn (): array => $items]);
    }

    /** @param list<callable(): array> $payloads one payload per fetch */
    private function syncProvider(array $payloads): SyncEvents
    {
        $client = new MockHttpClient(function (string $method, string $url, array $options) use (&$payloads): MockResponse {
            self::assertSame('GET', $method);
            self::assertSame('https://bitrix.example.test/events', $url);
            self::assertContains('X-Integration-Secret: integration-secret', $options['headers']);
            self::assertNotEmpty($payloads);
            $items = (array_shift($payloads))();

            return new MockResponse(json_encode(['schemaVersion' => 2, 'items' => $items], JSON_THROW_ON_ERROR));
        });

        return new SyncEvents(
            new BitrixEventSource($client, 'https://bitrix.example.test/events', 'integration-secret'),
            new ImportEvent($this->manager),
            $this->manager,
        );
    }

    private function service(MockHttpClient $client): SyncEvents
    {
        return new SyncEvents(
            new BitrixEventSource($client, 'https://bitrix.example.test/events', 'integration-secret'),
            new ImportEvent($this->manager),
            $this->manager,
        );
    }
}
