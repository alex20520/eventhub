<?php

declare(strict_types=1);

namespace App\Tests\Event;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Process\InputStream;
use Symfony\Component\Process\Process;

#[TestDox('Конкурентный импорт общего объекта (спикера)')]
final class SharedSpeakerRaceTest extends KernelTestCase
{
    #[TestDox('Два процесса импортируют разные события с общим спикером: версия 4 не перетирает версию 5')]
    public function testConcurrentImportsOfSharedSpeakerKeepTheNewerVersion(): void
    {
        self::bootKernel();
        $prefix = 'test-speaker-race-'.bin2hex(random_bytes(8));
        $processes = [];
        $inputs = [];

        try {
            // Two independent connections import different events that share one
            // speaker ID: one carries version 5, the other the older version 4.
            foreach ([[$prefix.'-a', 'Event A', 5, 'Newer name'], [$prefix.'-b', 'Event B', 4, 'Older name']] as $args) {
                $input = new InputStream();
                $process = new Process(
                    [PHP_BINARY, __DIR__.'/../Fixtures/orm-shared-speaker-race.php', ...$args],
                    dirname(__DIR__, 2),
                    ['APP_ENV' => 'test', 'APP_DEBUG' => '1'],
                    $input,
                    30,
                );
                $inputs[] = $input;
                $processes[] = $process;
                $process->start();
            }
            foreach ($processes as $process) {
                self::assertTrue(
                    $process->waitUntil(static fn (string $type, string $output): bool => str_contains($output, 'READY')),
                    $process->getErrorOutput(),
                );
            }
            foreach ($inputs as $input) {
                $input->write("GO\n");
                $input->close();
            }
            foreach ($processes as $process) {
                self::assertSame(0, $process->wait(), $process->getErrorOutput());
                self::assertStringContainsString('Imported: 1', $process->getOutput());
            }

            // The shared row exists once and carries the newer version; both
            // events are linked to it.
            $connection = self::getContainer()->get(Connection::class);
            $speaker = $connection->fetchAssociative('SELECT source_version, name, name_en FROM speaker WHERE source_id = ?', ['spk-race']);
            self::assertNotNull($speaker);
            self::assertSame(5, (int) $speaker['source_version']);
            self::assertSame('Newer name', $speaker['name']);
            self::assertSame('EN Newer name', $speaker['name_en']);
            $venue = $connection->fetchAssociative("SELECT source_version, name_en, address_en FROM venue WHERE source_id = 'venue-race'");
            self::assertSame(5, (int) $venue['source_version']);
            self::assertSame('EN Newer name', $venue['name_en']);
            self::assertSame('', $venue['address_en']);

            foreach ([$prefix.'-a', $prefix.'-b'] as $eventId) {
                $links = $connection->fetchOne('SELECT COUNT(*) FROM event_speaker WHERE event_id = ? AND speaker_id = ?', [$eventId, 'spk-race']);
                self::assertSame(1, (int) $links);
            }
        } finally {
            foreach ($processes as $process) {
                if ($process->isRunning()) {
                    $process->stop();
                }
            }
            $connection = self::getContainer()->get(Connection::class);
            $connection->executeStatement('DELETE FROM event_content WHERE source_id LIKE ?', [$prefix.'%']);
            $connection->executeStatement("DELETE FROM speaker WHERE source_id = 'spk-race'");
            $connection->executeStatement("DELETE FROM venue WHERE source_id = 'venue-race'");
            self::ensureKernelShutdown();
        }
    }
}
