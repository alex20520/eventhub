<?php

declare(strict_types=1);

namespace App\Tests\Event;

use App\Event\GetEvent;
use App\Event\ImportEvent;
use App\Event\Integration\Bitrix\BitrixEventSource;
use App\Event\Repository\EventRepository;
use App\Event\SyncEvents;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

#[TestDox('Структурированная программа: импорт, ORM и PostgreSQL')]
final class ProgrammeItemsImportTest extends KernelTestCase
{
    private Connection $connection;
    private EntityManagerInterface $manager;
    private string $sourceId;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->connection = self::getContainer()->get(Connection::class);
        $this->manager = self::getContainer()->get(EntityManagerInterface::class);
        $this->sourceId = 'programme-'.bin2hex(random_bytes(8));
        $this->connection->beginTransaction();
    }

    protected function tearDown(): void
    {
        $this->connection->rollBack();
        $this->manager->clear();
        parent::tearDown();
    }

    #[TestDox('Старый снимок создаёт null, затем сохраняет уже импортированную программу')]
    public function testOlderSnapshotsPreserveProgrammeAndLegacyTexts(): void
    {
        self::assertSame(1, $this->sync($this->snapshot(1))->applied);
        self::assertNull($this->read());
        $items = [$this->item('first'), $this->item('second')];
        self::assertSame(1, $this->sync($this->snapshot(2) + ['programmeItems' => $items])->applied);
        self::assertEquals($items, $this->read());
        self::assertSame(1, $this->sync($this->snapshot(3))->applied);
        self::assertEquals($items, $this->read());
        self::assertSame('Старый текст программы', $this->connection->fetchOne(
            "SELECT programme FROM event_translation WHERE event_id = ? AND locale = 'ru'", [$this->sourceId],
        ));
        $this->manager->clear();
        $orm = self::getContainer()->get(EventRepository::class)->findBySourceId($this->sourceId);
        self::assertEquals($items, $orm->programmeItems);
        self::assertEquals($items, $orm->withOrganizerId('42')->programmeItems);
    }

    #[TestDox('Массив заменяется целиком с сохранением порядка, [] и null различаются')]
    public function testReplacementRemovalExplicitEmptyAndNull(): void
    {
        $items = [$this->item('first'), $this->item('second'), $this->item('third')];
        $this->sync($this->snapshot(1) + ['programmeItems' => $items]);
        $items = [$items[2], $items[0]];
        $this->sync($this->snapshot(2) + ['programmeItems' => $items]);
        self::assertEquals($items, $this->read());
        self::assertSame(['third', 'first'], array_column($this->read(), 'id'));
        $this->sync($this->snapshot(3) + ['programmeItems' => []]);
        self::assertSame([], $this->read());
        self::assertSame('[]', $this->connection->fetchOne('SELECT programme_items::text FROM event_content WHERE source_id = ?', [$this->sourceId]));
        $this->sync($this->snapshot(4) + ['programmeItems' => null]);
        self::assertNull($this->read());
        self::assertNull($this->connection->fetchOne('SELECT programme_items FROM event_content WHERE source_id = ?', [$this->sourceId]));
    }

    #[TestDox('Повтор и запоздавшая версия не возвращают удалённые пункты')]
    public function testRepeatedAndStaleSnapshotsAreNoOps(): void
    {
        $this->sync($this->snapshot(5) + ['programmeItems' => [$this->item('current')]]);
        foreach ([5, 4] as $version) {
            self::assertSame(1, $this->sync($this->snapshot($version) + ['programmeItems' => [$this->item('old')]])->stale);
        }
        self::assertSame(['current'], array_column($this->read(), 'id'));
    }

    #[TestDox('Невалидный пункт не меняет программу, тексты и вместимость; диагностика сохраняется')]
    public function testInvalidProgrammeIsAtomicAndRecoveryClearsDiagnostic(): void
    {
        $items = [$this->item('first')];
        $this->sync($this->snapshot(1) + ['programmeItems' => $items]);
        $invalid = $this->snapshot(2) + ['programmeItems' => [$items[0], $items[0]]];
        $invalid['capacity'] = 3;
        $invalid['translations']['ru']['title'] = 'Не сохранять';
        self::assertSame(1, $this->sync($invalid)->invalid);
        self::assertEquals($items, $this->read());
        $row = $this->connection->fetchAssociative('SELECT source_version, title, capacity, last_invalid_version, last_error FROM event_content WHERE source_id = ?', [$this->sourceId]);
        self::assertSame(1, $row['source_version']);
        self::assertSame('Мероприятие', $row['title']);
        self::assertSame(100, $row['capacity']);
        self::assertSame(2, $row['last_invalid_version']);
        self::assertStringContainsString('programmeItems[1].id', $row['last_error']);
        $this->sync($this->snapshot(3) + ['programmeItems' => []]);
        self::assertSame([], $this->read());
        self::assertNull($this->connection->fetchOne('SELECT last_error FROM event_content WHERE source_id = ?', [$this->sourceId]));
    }

    #[TestDox('Исходные EN null и пустые строки хранятся без русского fallback')]
    public function testRawEnglishStatesAndHttpObjectTypes(): void
    {
        $item = $this->item('first');
        $this->sync($this->snapshot(1) + ['programmeItems' => [$item]]);
        self::assertSame(['title' => '', 'description' => null], $this->read()[0]['translations']['en']);
        $item['translations']['en'] = new \stdClass();
        $this->sync($this->snapshot(2) + ['programmeItems' => [$item]]);
        self::assertSame(['title' => null, 'description' => null], $this->read()[0]['translations']['en']);
        $item['translations']['en'] = [];
        self::assertSame(1, $this->sync($this->snapshot(3) + ['programmeItems' => [$item]])->invalid);
        self::assertNull($this->read()[0]['translations']['en']['title']);
    }

    #[TestDox('Предельная программа хранится в JSONB без потерь, JSONB не меняет порядок массива')]
    public function testMaximumProgrammeRoundTripsThroughPostgres(): void
    {
        $items = [];
        for ($i = 0; $i < 100; ++$i) {
            $item = $this->item(str_pad((string) $i, 100, 'x'));
            foreach (['ru', 'en'] as $locale) {
                $item['translations'][$locale] = ['title' => str_repeat("\u{1F600}", 255), 'description' => str_repeat('я', 500)];
            }
            $items[] = $item;
        }
        self::assertSame(1, $this->sync($this->snapshot(1) + ['programmeItems' => $items])->applied);
        self::assertEquals($items, $this->read());
        self::assertSame(array_column($items, 'id'), array_column($this->read(), 'id'));
        self::assertSame('jsonb', $this->connection->fetchOne(
            "SELECT data_type FROM information_schema.columns WHERE table_name = 'event_content' AND column_name = 'programme_items'",
        ));
    }

    private function read(): ?array
    {
        $this->manager->clear();

        return self::getContainer()->get(GetEvent::class)->get($this->sourceId)->programmeItems;
    }

    private function sync(array $snapshot): \App\Event\SyncResult
    {
        $source = new BitrixEventSource(new MockHttpClient(new MockResponse(json_encode([
            'schemaVersion' => 2, 'items' => [$snapshot],
        ], JSON_THROW_ON_ERROR))), 'https://bitrix.example.test/events', 'test-secret');

        return (new SyncEvents($source, new ImportEvent($this->manager), $this->manager))->sync();
    }

    private function snapshot(int $version): array
    {
        return [
            'sourceId' => $this->sourceId, 'sourceVersion' => $version, 'published' => true,
            'startsAt' => '2026-12-18T19:00:00+03:00', 'timezone' => 'Europe/Moscow', 'capacity' => 100,
            'venue' => null, 'speakers' => [],
            'translations' => [
                'ru' => ['title' => 'Мероприятие', 'description' => 'Полный текст', 'programme' => 'Старый текст программы'],
                'en' => ['title' => null, 'description' => null, 'programme' => null],
            ],
        ];
    }

    private function item(string $id): array
    {
        return [
            'id' => $id, 'startsAt' => '2026-12-18T18:00:00+03:00',
            'translations' => [
                'ru' => ['title' => 'Доклад', 'description' => 'Описание'],
                'en' => ['title' => '', 'description' => null],
            ],
        ];
    }
}
