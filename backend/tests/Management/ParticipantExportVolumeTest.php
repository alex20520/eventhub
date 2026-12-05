<?php

declare(strict_types=1);

namespace App\Tests\Management;

use App\Management\ParticipantExport;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\DoctrineDbalPostgreSqlStore;

final class ParticipantExportVolumeTest extends KernelTestCase
{
    public function testFullExportAndAudit(): void
    {
        self::bootKernel();
        $db = self::getContainer()->get(Connection::class);
        $fixture = new ParticipantExportFixture($db);
        $event = 'csv-test-'.bin2hex(random_bytes(10));
        $actor = $fixture->seed($event)['actor'];
        $export = self::getContainer()->get(ParticipantExport::class);
        try {
            self::assertSame(403, $export->prepare($event, $actor, 'organizer', ['status' => 'confirmed'])->getStatusCode());
            $second = \Doctrine\DBAL\DriverManager::getConnection($db->getParams());
            $lock = (new LockFactory(new DoctrineDbalPostgreSqlStore($second)))->createLock("participant-export/$actor/$event");
            self::assertTrue($lock->acquire());
            try {
                self::assertSame(409, $export->prepare($event, $actor, 'admin', ['status' => 'confirmed'])->getStatusCode());
            } finally {
                $lock->release();
            }
            self::assertEquals(0, $db->fetchOne('SELECT count(*) FROM export_audit WHERE event_id=?', [$event]));
            $start = hrtime(true);
            $response = $export->prepare($event, $actor, 'admin', ['status' => 'confirmed']);
            $audit = $db->fetchAssociative('SELECT * FROM export_audit WHERE event_id=?', [$event]);
            self::assertSame('generated', $audit['state']);
            self::assertEquals(15000, $audit['row_count']);
            ob_start();
            $response->sendContent();
            $bytes = ob_get_clean();
            self::assertEquals(strlen($bytes), $audit['byte_count']);
            $stream = fopen('php://temp', 'w+b');
            fwrite($stream, $bytes);
            rewind($stream);
            self::assertSame("e-mail;имя;дата записи;статус записи\r\n", fgets($stream));
            $seen = [];
            while (false !== ($row = fgetcsv($stream, null, ';', '"', ''))) {
                $n = (int) $row[0];
                if ($n < 1 || $n > 15000 || isset($seen[$n]) || $row !== ["$n@example.test", ParticipantExportFixture::NAME, '02.01.2026 09:00', 'confirmed']) {
                    self::fail('Некорректная запись CSV');
                }
                $seen[$n] = true;
            }
            fclose($stream);
            self::assertCount(15000, $seen);
            fprintf(STDERR, "CSV rows=15000 bytes=%d elapsed_ms=%.1f peak_bytes=%d memory_limit=%s\n", strlen($bytes), (hrtime(true)-$start)/1e6, memory_get_peak_usage(true), ini_get('memory_limit'));
            $empty = $export->prepare($event, $actor, 'admin', ['status' => 'expired']);
            ob_start();
            $empty->sendContent();
            self::assertSame("e-mail;имя;дата записи;статус записи\r\n", ob_get_clean());
        } finally {
            $fixture->cleanup($event);
        }
    }
}
