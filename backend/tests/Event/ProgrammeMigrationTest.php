<?php

declare(strict_types=1);

namespace App\Tests\Event;

use Doctrine\DBAL\Connection;
use Doctrine\Migrations\Configuration\Connection\ExistingConnection;
use Doctrine\Migrations\Configuration\Migration\ConfigurationArray;
use Doctrine\Migrations\DependencyFactory;
use Doctrine\Migrations\Tools\Console\Command\MigrateCommand;
use DoctrineMigrations\Version20261124144725;
use DoctrineMigrations\Version20261127084732;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Tester\CommandTester;

#[TestDox('Миграция структурированной программы')]
final class ProgrammeMigrationTest extends KernelTestCase
{
    #[TestDox('Существующее содержимое и переводы сохраняются; повтор миграции не очищает программу')]
    public function testExistingContentIsPreservedAndNewColumnDefaultsToNull(): void
    {
        self::bootKernel();
        $connection = self::getContainer()->get(Connection::class);
        $schema = 'programme_migration_'.bin2hex(random_bytes(8));
        $connection->beginTransaction();
        try {
            $connection->executeStatement('CREATE SCHEMA '.$schema);
            $connection->executeStatement('SET LOCAL search_path TO '.$schema);
            $this->migrate($connection, Version20261124144725::class);
            $connection->executeStatement(
                'INSERT INTO event_content (source_id, title, description, starts_at, timezone, capacity) VALUES (?, ?, ?, ?, ?, ?)',
                ['legacy', 'Название', 'Полный текст', '2026-12-18T19:00:00+03:00', 'Europe/Moscow', 100],
            );
            foreach (['ru', 'en'] as $locale) {
                $connection->executeStatement(
                    'INSERT INTO event_translation (event_id, locale, title, description, programme) VALUES (?, ?, ?, ?, ?)',
                    ['legacy', $locale, 'Title '.$locale, 'Body '.$locale, 'Programme '.$locale],
                );
            }
            $before = $connection->fetchAssociative('SELECT * FROM event_content WHERE source_id = ?', ['legacy']);
            $translations = $connection->fetchAllAssociative('SELECT * FROM event_translation ORDER BY locale');
            $this->migrate($connection, Version20261127084732::class);
            $after = $connection->fetchAssociative('SELECT * FROM event_content WHERE source_id = ?', ['legacy']);
            self::assertArrayHasKey('programme_items', $after);
            self::assertNull($after['programme_items']);
            unset($after['programme_items']);
            self::assertSame($before, $after);
            self::assertSame($translations, $connection->fetchAllAssociative('SELECT * FROM event_translation ORDER BY locale'));
            $connection->executeStatement("UPDATE event_content SET programme_items = '[]' WHERE source_id = 'legacy'");
            $this->migrate($connection, Version20261127084732::class);
            self::assertSame('[]', $connection->fetchOne("SELECT programme_items::text FROM event_content WHERE source_id = 'legacy'"));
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
