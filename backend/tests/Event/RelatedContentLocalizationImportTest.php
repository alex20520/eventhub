<?php

declare(strict_types=1);

namespace App\Tests\Event;

use App\Event\GetEvent;
use App\Event\ImportEvent;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class RelatedContentLocalizationImportTest extends KernelTestCase
{
    private Connection $connection;
    private EntityManagerInterface $manager;
    private string $id;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->connection = self::getContainer()->get(Connection::class);
        $this->manager = self::getContainer()->get(EntityManagerInterface::class);
        $this->id = 'related-'.bin2hex(random_bytes(8));
        $this->connection->beginTransaction();
    }

    protected function tearDown(): void
    {
        $this->connection->rollBack();
        $this->manager->clear();
        parent::tearDown();
    }

    public function testPresenceOwnEmptyAndNullInAllImportBranches(): void
    {
        $this->apply($this->snapshot(1, 1));
        self::assertSame([null, null, null], $this->english());
        $snapshot = $this->snapshot(2, 2);
        $snapshot['speakers'][0]['nameEn'] = 'Speaker';
        $snapshot['venue']['nameEn'] = 'Venue';
        $snapshot['venue']['addressEn'] = '';
        $this->apply($snapshot);
        self::assertSame(['Speaker', 'Venue', ''], $this->english());
        $this->apply($this->snapshot(3, 3));
        self::assertSame(['Speaker', 'Venue', ''], $this->english());
        $snapshot = $this->snapshot(4, 4);
        $snapshot['speakers'][0]['nameEn'] = null;
        $snapshot['venue']['nameEn'] = '';
        $snapshot['venue']['addressEn'] = null;
        $this->apply($snapshot);
        self::assertSame([null, '', null], $this->english());
        $event = self::getContainer()->get(GetEvent::class)->get($this->id);
        self::assertNull($event->speakers[0]->speaker->nameEn);
        self::assertSame('', $event->venue->nameEn);
        self::assertNull($event->venue->addressEn);
        self::assertSame([null, '', null], $this->english());

        // Within one unit of work, an older snapshot must also preserve
        // translations on a shared entity scheduled for its first insert.
        $first = $this->snapshot(1, 1, '-pending');
        $first['speakers'][0]['nameEn'] = '';
        $first['venue']['nameEn'] = 'Own venue';
        $first['venue']['addressEn'] = 'Own address';
        $import = new ImportEvent($this->manager);
        self::assertSame(ImportEvent::APPLIED, $import->apply($first));
        self::assertSame(ImportEvent::APPLIED, $import->apply($this->snapshot(2, 2, '-pending')));
        $this->manager->flush();
        $this->manager->clear();
        self::assertSame('', $this->connection->fetchOne('SELECT name_en FROM speaker WHERE source_id = ?', [$this->id.'-speaker-pending']));
        self::assertSame('Own address', $this->connection->fetchOne('SELECT address_en FROM venue WHERE source_id = ?', [$this->id.'-venue-pending']));
    }

    public function testSharedOwnVersionsAndAtomicValidation(): void
    {
        $snapshot = $this->snapshot(1, 10);
        $snapshot['speakers'][0]['nameEn'] = 'Latest';
        $snapshot['venue']['addressEn'] = 'Latest address';
        $this->apply($snapshot);
        $old = $this->snapshot(2, 9);
        $old['speakers'][0]['nameEn'] = 'Stale';
        $old['venue']['addressEn'] = 'Stale address';
        $this->apply($old);
        self::assertSame(['Latest', null, 'Latest address'], $this->english());
        foreach ([
            ['speakers', 'nameEn', str_repeat('я', 256)],
            ['speakers', 'bioEn', str_repeat('я', 65536)],
            ['speakers', 'bioRu', []], ['speakers', 'name', '  '],
            ['venue', 'nameEn', false], ['venue', 'addressEn', str_repeat('я', 1001)],
            ['venue', 'address', []],
        ] as $index => [$kind, $field, $value]) {
            $bad = $this->snapshot(3 + $index, 11);
            if ($kind === 'speakers') {
                $bad['speakers'][0][$field] = $value;
            } else {
                $bad['venue'][$field] = $value;
            }
            self::assertSame(ImportEvent::INVALID, $this->apply($bad));
            self::assertSame(['Latest', null, 'Latest address'], $this->english());
        }
    }

    private function english(): array
    {
        return [
            $this->connection->fetchOne('SELECT name_en FROM speaker WHERE source_id = ?', [$this->id.'-speaker']),
            $this->connection->fetchOne('SELECT name_en FROM venue WHERE source_id = ?', [$this->id.'-venue']),
            $this->connection->fetchOne('SELECT address_en FROM venue WHERE source_id = ?', [$this->id.'-venue']),
        ];
    }

    private function apply(array $snapshot): string
    {
        $result = (new ImportEvent($this->manager))->apply($snapshot);
        $this->manager->flush();
        $this->manager->clear();

        return $result;
    }

    private function snapshot(int $eventVersion, int $relatedVersion, string $suffix = ''): array
    {
        return [
            'sourceId' => $this->id.$suffix, 'sourceVersion' => $eventVersion, 'published' => true,
            'startsAt' => '2026-12-18T19:00:00+03:00', 'timezone' => 'Europe/Moscow', 'capacity' => 100,
            'venue' => ['sourceId' => $this->id.'-venue'.$suffix, 'sourceVersion' => $relatedVersion, 'name' => 'Площадка', 'address' => 'Адрес'],
            'speakers' => [['sourceId' => $this->id.'-speaker'.$suffix, 'sourceVersion' => $relatedVersion, 'position' => 0, 'name' => 'Спикер', 'bioRu' => 'Биография', 'bioEn' => null]],
            'translations' => ['ru' => ['title' => 'Event', 'description' => 'Body']],
        ];
    }
}
