<?php

declare(strict_types=1);

namespace App\Tests\Event;

use App\Event\Repository\EventRepository;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Process\InputStream;
use Symfony\Component\Process\Process;

#[TestDox('Конкурентный импорт в PostgreSQL')]
final class ConcurrentImportTest extends KernelTestCase
{
    #[TestDox('Два процесса одновременно импортируют новый sourceId: в БД одна запись с новой версией')]
    public function testConcurrentImportsOfANewSourceIdBothSucceedWithoutDuplicates(): void
    {
        self::bootKernel();
        $sourceId = 'test-concurrent-'.bin2hex(random_bytes(8));
        $processes = [];
        $inputs = [];

        try {
            foreach ([1 => 'First import', 2 => 'Second import'] as $version => $title) {
                $input = new InputStream();
                $process = new Process(
                    [PHP_BINARY, __DIR__.'/../Fixtures/orm-concurrent-import.php', $sourceId, $title, (string) $version],
                    dirname(__DIR__, 2),
                    ['APP_ENV' => 'test', 'APP_DEBUG' => '1'],
                    $input,
                    15,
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

            $repository = self::getContainer()->get(EventRepository::class);
            self::assertSame(1, $repository->count(['sourceId' => $sourceId]));
            $stored = $repository->findBySourceId($sourceId);
            self::assertNotNull($stored);
            self::assertSame('Second import', $stored->translations['ru']->title);
            self::assertSame(2, $stored->sourceVersion);
        } finally {
            foreach ($processes as $process) {
                if ($process->isRunning()) {
                    $process->stop();
                }
            }
            $manager = self::getContainer()->get(EntityManagerInterface::class);
            $event = self::getContainer()->get(EventRepository::class)->find($sourceId);
            if (null !== $event) {
                $manager->remove($event);
                $manager->flush();
            }
            self::ensureKernelShutdown();
        }
    }
}
