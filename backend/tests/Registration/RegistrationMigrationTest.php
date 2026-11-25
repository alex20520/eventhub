<?php

declare(strict_types=1);

namespace App\Tests\Registration;

use Doctrine\DBAL\Connection;
use DoctrineMigrations\Version20261122174932;
use DoctrineMigrations\Version20261124000100;
use DoctrineMigrations\Version20261124144725;
use PHPUnit\Framework\Attributes\TestDox;
use Doctrine\Migrations\Configuration\Connection\ExistingConnection;
use Doctrine\Migrations\Configuration\Migration\ConfigurationArray;
use Doctrine\Migrations\DependencyFactory;
use Doctrine\Migrations\Tools\Console\Command\MigrateCommand;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Tester\CommandTester;

#[TestDox('Миграции регистрации')]
final class RegistrationMigrationTest extends KernelTestCase
{
    private Connection $db;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->db = self::getContainer()->get(Connection::class);
    }

    protected function tearDown(): void
    {
        self::ensureKernelShutdown();
    }

    #[TestDox('Пробный запуск только выводит SQL обеих версий, а реальный переход добавляет снимок ответа')]
    public function testDryRunDoesNotChangePreviousReleaseAndMigrationAddsResponseSnapshot(): void
    {
        $schema = 'registration_migration_'.bin2hex(random_bytes(8));
        $this->db->beginTransaction();

        try {
            $this->db->executeStatement('CREATE SCHEMA '.$schema);
            $this->db->executeStatement('SET LOCAL search_path TO '.$schema);

            $this->migrateTo(Version20261122174932::class);
            $dryRun = $this->migrateTo(Version20261124144725::class, true);
            $output = $dryRun->getDisplay();

            self::assertStringContainsString('CREATE TABLE registration_request_key', $output);
            self::assertStringContainsString('ALTER TABLE registration_request_key ADD response_snapshot JSON NOT NULL', $output);
            self::assertNull($this->db->fetchOne('SELECT to_regclass(?)', ['registration_request_key']));
            self::assertSame([], $this->db->fetchFirstColumn(
                'SELECT version FROM doctrine_migration_versions WHERE version IN (?, ?)',
                [Version20261124000100::class, Version20261124144725::class],
            ));

            $this->migrateTo(Version20261124144725::class);

            self::assertSame('json', $this->db->fetchOne(
                "SELECT data_type FROM information_schema.columns
                 WHERE table_schema = ? AND table_name = 'registration_request_key'
                   AND column_name = 'response_snapshot'",
                [$schema],
            ));
        } finally {
            if ($this->db->isTransactionActive()) {
                $this->db->rollBack();
            }
        }
    }

    private function migrateTo(string $version, bool $dryRun = false): CommandTester
    {
        $factory = DependencyFactory::fromConnection(
            new ConfigurationArray(['migrations_paths' => ['DoctrineMigrations' => self::$kernel->getProjectDir().'/migrations']]),
            new ExistingConnection($this->db),
        );
        $tester = new CommandTester(new MigrateCommand($factory));
        $options = [
            'version' => $version,
        ];
        if ($dryRun) {
            $options['--dry-run'] = true;
        }

        $status = $tester->execute($options, [
            'interactive' => false,
            'verbosity' => OutputInterface::VERBOSITY_DEBUG,
        ]);
        self::assertSame(0, $status, $tester->getDisplay());

        return $tester;
    }
}
