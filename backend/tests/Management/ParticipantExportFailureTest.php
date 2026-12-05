<?php

declare(strict_types=1);

namespace App\Tests\Management;

use App\Management\{ExportAudit, ParticipantExport};
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpKernel\Log\Logger;
use Symfony\Component\Lock\{LockFactory, SharedLockInterface};

final class ParticipantExportFailureTest extends KernelTestCase
{
    public static function failures(): iterable
    {
        yield 'до получения exportId' => ['access', false];
        yield 'сбой обязательного начала аудита' => ['audit_start', false];
        yield 'сбой CSV с сохранённым failed-аудитом' => ['csv_rows', false];
        yield 'первичная причина при сбоях всей очистки' => ['csv_rows', true];
    }

    #[DataProvider('failures')]
    public function testSafeDiagnosticPreservesOriginalFailure(string $phase, bool $cleanupFails): void
    {
        $private = 'Анна anna@example.test Bearer secret-token SELECT * FROM registration WHERE email = :email';
        $primary = new \RuntimeException($private);
        $db = $this->createMock(Connection::class);
        $db->method('fetchAssociative')->willReturnCallback(static function () use ($phase, $primary): array {
            if ('access' === $phase) {
                throw $primary;
            }
            return ['permitted' => 1, 'timezone' => 'UTC', 'at' => '2026-01-02T00:00:00Z'];
        });
        $exportId = 'c0d55790-5976-461d-a389-5c137f53abc7';
        $db->method('fetchOne')->willReturnCallback(static function () use ($phase, $primary, $exportId): string {
            if ('audit_start' === $phase) {
                throw $primary;
            }
            return $exportId;
        });
        $db->method('fetchAllAssociative')->willThrowException($primary);
        $db->method('isTransactionActive')->willReturn('csv_rows' === $phase);
        $db->expects('csv_rows' === $phase ? self::once() : self::never())->method('rollBack')
            ->willReturnCallback(static function () use ($cleanupFails, $private): void {
                if ($cleanupFails) {
                    throw new \LogicException($private.' rollback');
                }
            });
        $failedAudit = false;
        $db->method('executeStatement')->willReturnCallback(static function (string $sql) use ($cleanupFails, $private, &$failedAudit): int {
            if (str_starts_with($sql, 'UPDATE export_audit')) {
                $failedAudit = true;
                if ($cleanupFails) {
                    throw new \LogicException($private.' audit');
                }
            }
            return 1;
        });
        $lock = $this->createMock(SharedLockInterface::class);
        $lock->method('acquire')->willReturn(true);
        $lock->expects('access' === $phase ? self::never() : self::once())->method('release')
            ->willReturnCallback(static function () use ($cleanupFails, $private): void {
                if ($cleanupFails) {
                    throw new \LogicException($private.' lock');
                }
            });
        $locks = $this->createMock(LockFactory::class);
        $locks->expects('access' === $phase ? self::never() : self::once())->method('createLock')
            ->with('participant-export/private-actor/private-event', 300.0, false)->willReturn($lock);
        $output = fopen('php://memory', 'w+b');
        $export = new ParticipantExport($db, $locks, new ExportAudit($db), new Logger('error', $output));
        try {
            try {
                $export->prepare('private-event', 'private-actor', 'admin', [], 'EH-REQ-test');
                self::fail('Ожидался сбой выгрузки');
            } catch (\RuntimeException $error) {
                self::assertSame($primary, $error);
            }
            rewind($output);
            $log = stream_get_contents($output);
            self::assertSame(1, substr_count($log, 'participant_export_failed'));
            self::assertStringContainsString('requestId=EH-REQ-test', $log);
            self::assertStringContainsString('exportId='.('csv_rows' === $phase ? $exportId : ''), $log);
            self::assertStringContainsString('phase='.$phase.' reason=runtime_error', $log);
            self::assertSame('csv_rows' === $phase, $failedAudit);
            if ($cleanupFails) {
                self::assertStringContainsString('cleanupFailures=rollback,audit_failed,lock_release', $log);
            }
            foreach ([$private, 'Анна', 'anna@example.test', 'Bearer', 'secret-token', 'SELECT', ':email', 'private-actor', 'private-event'] as $secret) {
                self::assertStringNotContainsString($secret, $log);
            }
        } finally {
            fclose($output);
        }
    }
}
