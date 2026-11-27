<?php

declare(strict_types=1);

namespace App\Tests\Event;

use Doctrine\DBAL\Connection;
use Doctrine\Migrations\Configuration\Connection\ExistingConnection;
use Doctrine\Migrations\Configuration\Migration\ConfigurationArray;
use Doctrine\Migrations\DependencyFactory;
use Doctrine\Migrations\Tools\Console\Command\MigrateCommand;
use DoctrineMigrations\Version20261127084732;
use DoctrineMigrations\Version20261127091635;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Tester\CommandTester;

final class EventContentFieldsMigrationTest extends KernelTestCase
{
    public function testAddingNullableFieldsPreservesContentAndRepeatDoesNotBackfill(): void
    {
        self::bootKernel();
        $connection = self::getContainer()->get(Connection::class);
        $connection->beginTransaction();
        try {
            $schema = 'content_fields_'.bin2hex(random_bytes(8));
            $connection->executeStatement('CREATE SCHEMA '.$schema);
            $connection->executeStatement('SET LOCAL search_path TO '.$schema);
            $this->migrate($connection, Version20261127084732::class);
            $connection->executeStatement(
                "INSERT INTO event_content (source_id, title, description, starts_at, timezone, capacity) VALUES ('legacy', 'Title', 'Full body', '2026-12-18T19:00:00+03:00', 'Europe/Moscow', 100)",
            );
            $connection->executeStatement("INSERT INTO event_translation (event_id, locale, title, description, programme) VALUES ('legacy', 'en', 'English title', 'English full body', 'Programme')");
            $connection->executeStatement("INSERT INTO speaker (source_id, source_version, name, bio_ru, bio_en) VALUES ('speaker', 1, 'Name', 'Bio RU', 'Bio EN')");
            $connection->executeStatement("INSERT INTO venue (source_id, source_version, name, address) VALUES ('venue', 1, 'Venue', 'Address')");
            $before = [];
            foreach (['event_content', 'event_translation', 'speaker', 'venue'] as $table) {
                $before[$table] = $connection->fetchAssociative('SELECT * FROM '.$table);
            }
            $this->migrate($connection, Version20261127091635::class);
            foreach (['event_content' => ['summary', 'ends_at'], 'event_translation' => ['summary'], 'speaker' => ['name_en'], 'venue' => ['name_en', 'address_en']] as $table => $columns) {
                $after = $connection->fetchAssociative('SELECT * FROM '.$table);
                foreach ($columns as $column) {
                    self::assertArrayHasKey($column, $after);
                    self::assertNull($after[$column]);
                    unset($after[$column]);
                }
                self::assertSame($before[$table], $after);
            }
            $connection->executeStatement("UPDATE event_content SET summary = 'Own summary', ends_at = '2026-12-18T22:00:00+03:00'");
            $connection->executeStatement("UPDATE speaker SET name_en = ''");
            $connection->executeStatement("UPDATE venue SET name_en = 'Own name', address_en = ''");
            $this->migrate($connection, Version20261127091635::class);
            self::assertSame('Own summary', $connection->fetchOne('SELECT summary FROM event_content'));
            self::assertNotNull($connection->fetchOne('SELECT ends_at FROM event_content'));
            self::assertSame('', $connection->fetchOne('SELECT name_en FROM speaker'));
            self::assertSame(['name_en' => 'Own name', 'address_en' => ''], $connection->fetchAssociative('SELECT name_en, address_en FROM venue'));
        } finally {
            $connection->rollBack();
            self::ensureKernelShutdown();
        }
    }

    private function migrate(Connection $connection, string $version): void
    {
        $factory = DependencyFactory::fromConnection(
            new ConfigurationArray(['migrations_paths' => ['DoctrineMigrations' => self::$kernel->getProjectDir().'/migrations']]),
            new ExistingConnection($connection),
        );
        $tester = new CommandTester(new MigrateCommand($factory));
        self::assertSame(0, $tester->execute(['version' => $version], ['interactive' => false]), $tester->getDisplay());
    }
}
