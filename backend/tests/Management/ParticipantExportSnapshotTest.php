<?php

declare(strict_types=1);

namespace App\Tests\Management;

use App\Management\ParticipantExport;
use Doctrine\DBAL\{Connection, DriverManager};
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class ParticipantExportSnapshotTest extends KernelTestCase
{
    public function testChangesBetweenBatchesAndPreparationFailure(): void
    {
        self::bootKernel();
        $writer = self::getContainer()->get(Connection::class);
        $reader = DriverManager::getConnection(['wrapperClass' => ObservedExportConnection::class] + $writer->getParams());
        $fixture = new ParticipantExportFixture($writer);
        $event = 'csv-test-'.bin2hex(random_bytes(8));
        $actor = $fixture->seed($event)['actor'];
        $export = new ParticipantExport($reader, self::getContainer()->get(\Symfony\Component\Lock\LockFactory::class), new \App\Management\ExportAudit($reader));
        try {
            $writer->executeStatement("UPDATE registration SET status='pending_payment', confirmed_at=NULL,
                hold_expires_at = CASE WHEN normalized_email='1@example.test' THEN now()-interval '1 minute'
                ELSE date_trunc('second', now())+interval '2 seconds' END, created_at='2026-01-03T00:00:00Z'
                WHERE event_id=? AND normalized_email IN ('1@example.test','2@example.test')", [$event]);
            $reader->afterBatch = function () use ($writer, $event): void {
                $writer->fetchOne("SELECT pg_sleep_until(hold_expires_at) FROM registration WHERE event_id=? AND normalized_email='2@example.test'", [$event]);
                $writer->transactional(function () use ($writer, $event): void {
                    $writer->executeStatement("SET LOCAL lock_timeout='1s'");
                    $writer->update('event_content', ['timezone' => 'UTC'], ['source_id' => $event]);
                    $writer->executeStatement("UPDATE registration SET status='cancelled',cancelled_at=now() WHERE event_id=?", [$event]);
                });
            };
            $response = $export->prepare($event, $actor, 'admin', ['status' => 'all']);
            self::assertSame(200, $response->getStatusCode());
            ob_start();
            $response->sendContent();
            $csv = fopen('php://temp', 'w+b');
            fwrite($csv, ob_get_clean());
            rewind($csv);
            fgets($csv);
            $counts = [];
            while (false !== ($row = fgetcsv($csv, null, ';', '"', ''))) {
                $expected = match ($row[0]) {
                    '1@example.test' => 'expired',
                    '2@example.test' => 'pending_payment',
                    default => 'confirmed',
                };
                self::assertSame($expected, $row[3]);
                self::assertSame('confirmed' === $expected ? '02.01.2026 09:00' : '03.01.2026 09:00', $row[2]);
                $counts[$expected] = ($counts[$expected] ?? 0) + 1;
            }
            fclose($csv);
            self::assertEquals(['confirmed' => 14998, 'pending_payment' => 1, 'expired' => 1], $counts);
            $audit = $writer->fetchAssociative('SELECT row_count,timezone FROM export_audit WHERE event_id=?', [$event]);
            self::assertEquals(15000, $audit['row_count']);
            self::assertSame('Asia/Tokyo', $audit['timezone']);
            $reader->afterBatch = static function () { throw new \RuntimeException('simulated_io_failure'); };
            try {
                $export->prepare($event, $actor, 'admin', ['status' => 'cancelled']);
                self::fail('Ожидался сбой подготовки');
            } catch (\RuntimeException $error) {
                self::assertSame('simulated_io_failure', $error->getMessage());
            }
            self::assertEquals(1, $writer->fetchOne("SELECT count(*) FROM export_audit WHERE event_id=? AND state='failed' AND generated_at IS NULL", [$event]));
            $reader->afterBatch = function () use ($writer, $event): void {
                $writer->executeStatement("DELETE FROM export_audit WHERE event_id=? AND state='started'", [$event]);
            };
            try {
                $export->prepare($event, $actor, 'admin', ['status' => 'confirmed']);
                self::fail('Ожидался отказ без обязательного аудита');
            } catch (\RuntimeException $error) {
                self::assertSame('csv_audit_failed', $error->getMessage());
            }
            self::assertSame(200, $export->prepare($event, $actor, 'admin', ['status' => 'confirmed'])->getStatusCode());
        } finally {
            $fixture->cleanup($event);
        }
    }
}

final class ObservedExportConnection extends Connection
{
    public ?\Closure $afterBatch = null;

    public function fetchAllAssociative(string $query, array $params = [], array $types = []): array
    {
        $rows = parent::fetchAllAssociative($query, $params, $types);
        $observe = $this->afterBatch;
        $this->afterBatch = null;
        $observe?->__invoke();
        return $rows;
    }
}
