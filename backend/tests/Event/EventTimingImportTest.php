<?php

declare(strict_types=1);

namespace App\Tests\Event;

use App\Event\GetEvent;
use App\Event\ImportEvent;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class EventTimingImportTest extends KernelTestCase
{
    private Connection $connection;
    private EntityManagerInterface $manager;
    private string $id;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->connection = self::getContainer()->get(Connection::class);
        $this->manager = self::getContainer()->get(EntityManagerInterface::class);
        $this->id = 'timing-'.bin2hex(random_bytes(8));
        $this->connection->beginTransaction();
    }

    protected function tearDown(): void
    {
        $this->connection->rollBack();
        $this->manager->clear();
        parent::tearDown();
    }

    public function testPresenceClearAndMergedIntervalAreAtomic(): void
    {
        self::assertSame(ImportEvent::APPLIED, $this->apply(1));
        self::assertNull($this->read());
        self::assertSame(ImportEvent::APPLIED, $this->apply(2, ['endsAt' => '2026-12-18T20:00:00+03:00']));
        self::assertSame('2026-12-18T20:00:00+03:00', $this->read());
        self::assertSame(ImportEvent::APPLIED, $this->apply(3));
        self::assertSame('2026-12-18T20:00:00+03:00', $this->read());
        self::assertSame(ImportEvent::INVALID, $this->apply(4, [
            'startsAt' => '2026-12-18T20:00:00+03:00', 'capacity' => 1,
            'programmeItems' => [], 'speakers' => [['invalid']],
        ]));
        // A valid old snapshot changing only the start is checked against the retained end.
        self::assertSame(ImportEvent::INVALID, $this->apply(5, ['startsAt' => '2026-12-18T20:00:00+03:00']));
        self::assertSame(3, $this->connection->fetchOne('SELECT source_version FROM event_content WHERE source_id = ?', [$this->id]));
        self::assertSame(100, $this->connection->fetchOne('SELECT capacity FROM event_content WHERE source_id = ?', [$this->id]));
        self::assertStringContainsString('endsAt', $this->connection->fetchOne('SELECT last_error FROM event_content WHERE source_id = ?', [$this->id]));
        self::assertSame(ImportEvent::APPLIED, $this->apply(6, ['endsAt' => null]));
        self::assertNull($this->read());
        self::assertSame(ImportEvent::STALE, $this->apply(3, ['endsAt' => '2026-12-18T23:00:00+03:00']));
        self::assertNull($this->read());
        self::assertNull($this->connection->fetchOne('SELECT last_error FROM event_content WHERE source_id = ?', [$this->id]));
    }

    public static function invalidEnds(): iterable
    {
        foreach ([
            '', false, [], '2026-12-18T18:59:59+03:00', '2026-12-18T19:00:00+03:00',
            '2026-12-18T22:00:00', '2026-12-18T22:00:00.1Z', '2026-02-30T22:00:00Z',
            '2026-12-18T24:00:00Z', '2026-12-18T22:00:60Z', '2026-12-18T22:00:00+24:00',
            '2026-12-18T22:00:00+03:60', '0000-12-18T22:00:00Z', "2026-12-18T22:00:00Z\n",
        ] as $index => $end) {
            yield (string) $index => [$end];
        }
    }

    #[DataProvider('invalidEnds')]
    public function testInvalidEndPreservesAllContent(mixed $end): void
    {
        $this->apply(1);
        self::assertSame(ImportEvent::INVALID, $this->apply(2, ['endsAt' => $end, 'capacity' => 1]));
        self::assertNull($this->read());
        self::assertSame(100, $this->connection->fetchOne('SELECT capacity FROM event_content WHERE source_id = ?', [$this->id]));
    }

    private function read(): ?string
    {
        $this->manager->clear();
        $event = self::getContainer()->get(GetEvent::class)->get($this->id);

        return $event->withOrganizerId('42')->endsAt?->setTimezone(new \DateTimeZone('Europe/Moscow'))->format(\DateTimeInterface::RFC3339);
    }

    private function apply(int $version, array $extra = []): string
    {
        $result = (new ImportEvent($this->manager))->apply(array_replace([
            'sourceId' => $this->id, 'sourceVersion' => $version, 'published' => true,
            'startsAt' => '2026-12-18T19:00:00+03:00', 'timezone' => 'Europe/Moscow', 'capacity' => 100,
            'venue' => null, 'speakers' => [], 'translations' => ['ru' => ['title' => 'Event', 'description' => 'Body']],
        ], $extra));
        $this->manager->flush();
        $this->manager->clear();

        return $result;
    }
}
