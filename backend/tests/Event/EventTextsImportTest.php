<?php

declare(strict_types=1);

namespace App\Tests\Event;

use App\Event\GetEvent;
use App\Event\ImportEvent;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class EventTextsImportTest extends KernelTestCase
{
    private Connection $connection;
    private EntityManagerInterface $manager;
    private string $id;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->connection = self::getContainer()->get(Connection::class);
        $this->manager = self::getContainer()->get(EntityManagerInterface::class);
        $this->id = 'texts-'.bin2hex(random_bytes(8));
        $this->connection->beginTransaction();
    }

    protected function tearDown(): void
    {
        $this->connection->rollBack();
        $this->manager->clear();
        parent::tearDown();
    }

    public function testOldAndNewFormatsAreDistinguishedIndependentlyPerLocale(): void
    {
        $this->apply(1, ['ru' => ['title' => 'RU', 'description' => 'Old full body']]);
        self::assertSame(['description' => 'Old full body', 'summary' => null], $this->texts('ru'));
        $this->apply(2, [
            'ru' => ['title' => 'RU', 'description' => 'Short', 'body' => 'Full'],
            'en' => ['title' => null, 'description' => 'Old English body'],
        ]);
        self::assertSame(['description' => 'Full', 'summary' => 'Short'], $this->texts('ru'));
        self::assertSame(['description' => 'Old English body', 'summary' => null], $this->texts('en'));
        $this->apply(3, [
            'ru' => ['title' => 'RU', 'description' => 'Changed old body'],
            'en' => ['title' => '', 'description' => '', 'body' => null],
        ]);
        self::assertSame(['description' => 'Changed old body', 'summary' => 'Short'], $this->texts('ru'));
        self::assertSame(['description' => null, 'summary' => ''], $this->texts('en'));
        $event = self::getContainer()->get(GetEvent::class)->get($this->id);
        self::assertSame('Short', $event->translations['ru']->summary);
        self::assertSame('', $event->translations['en']->summary);
        self::assertNull($event->translations['en']->description);
        self::assertSame('Short', $this->connection->fetchOne('SELECT summary FROM event_content WHERE source_id = ?', [$this->id]));
    }

    public function testNullAndExplicitEmptyAreNotMaterializedFallback(): void
    {
        foreach ([null, '', 'Текст на кириллице', 'Same as RU'] as $index => $value) {
            $this->apply($index + 1, [
                'ru' => ['title' => 'Same as RU', 'description' => 'Same as RU', 'body' => 'Same as RU'],
                'en' => ['title' => $value, 'description' => $value, 'body' => $value],
            ]);
            self::assertSame(['description' => $value, 'summary' => $value], $this->texts('en'));
            self::getContainer()->get(GetEvent::class)->get($this->id);
            self::assertSame(['description' => $value, 'summary' => $value], $this->texts('en'));
        }
    }

    public function testCompatibleRollbackExportKeepsFullBodiesInBothLanguages(): void
    {
        $translations = [
            'ru' => ['title' => 'RU', 'description' => 'Short RU', 'body' => 'Full RU body'],
            'en' => ['title' => 'EN', 'description' => 'Short EN', 'body' => 'Full EN body'],
        ];
        self::assertSame(ImportEvent::APPLIED, $this->apply(1, $translations));

        // Restore the old export semantics before resuming any old importer.
        foreach ($translations as &$translation) {
            $translation['description'] = $translation['body'];
            unset($translation['body']);
        }
        unset($translation);
        self::assertSame(ImportEvent::APPLIED, $this->apply(2, $translations));
        self::assertSame(['description' => 'Full RU body', 'summary' => 'Short RU'], $this->texts('ru'));
        self::assertSame(['description' => 'Full EN body', 'summary' => 'Short EN'], $this->texts('en'));
        self::assertSame('Full RU body', $this->connection->fetchOne('SELECT description FROM event_content WHERE source_id = ?', [$this->id]));
        self::assertSame(ImportEvent::STALE, $this->apply(2, $translations));
        self::assertSame(['description' => 'Full EN body', 'summary' => 'Short EN'], $this->texts('en'));
    }

    public function testUnicodeLimitsAndInvalidUpdateAreAtomic(): void
    {
        $translations = [
            'ru' => ['title' => 'RU', 'description' => str_repeat("\u{1F600}", 500), 'body' => str_repeat("\u{1F600}", 65535)],
            'en' => ['title' => null, 'description' => null, 'body' => ''],
        ];
        self::assertSame(ImportEvent::APPLIED, $this->apply(1, $translations));
        $before = $this->texts('ru');
        foreach ([
            ['description', str_repeat('я', 501)], ['description', false],
            ['body', str_repeat('я', 65536)], ['body', []], ['title', ['invalid']],
        ] as $index => [$field, $invalid]) {
            $bad = $translations;
            $bad['ru'][$field] = $invalid;
            self::assertSame(ImportEvent::INVALID, $this->apply($index + 2, $bad));
            self::assertSame($before, $this->texts('ru'));
            self::assertSame(1, $this->connection->fetchOne('SELECT source_version FROM event_content WHERE source_id = ?', [$this->id]));
        }
    }

    private function texts(string $locale): array
    {
        return $this->connection->fetchAssociative('SELECT description, summary FROM event_translation WHERE event_id = ? AND locale = ?', [$this->id, $locale]);
    }

    private function apply(int $version, array $translations): string
    {
        $result = (new ImportEvent($this->manager))->apply([
            'sourceId' => $this->id, 'sourceVersion' => $version, 'published' => true,
            'startsAt' => '2026-12-18T19:00:00+03:00', 'timezone' => 'Europe/Moscow', 'capacity' => 100,
            'venue' => null, 'speakers' => [], 'translations' => $translations,
        ]);
        $this->manager->flush();
        $this->manager->clear();

        return $result;
    }
}
