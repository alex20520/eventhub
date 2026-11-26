<?php

declare(strict_types=1);

namespace App\Tests\Event;

use App\Event\ImportEvent;
use App\Event\Integration\Bitrix\BitrixEventSource;
use App\Event\Integration\Bitrix\ImportJobQueue;
use App\Event\SyncEvents;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

#[TestDox('Повторные попытки и аренда заданий импорта Битрикса')]
final class BitrixImportWorkerTest extends KernelTestCase
{
    #[TestDox('После сбоя источника другой воркер повторяет импорт и завершает задание')]
    public function testFailedDeliveryIsRetriedByAnotherWorker(): void
    {
        self::bootKernel();
        $db = self::getContainer()->get(Connection::class);
        $eventId = 'worker-'.bin2hex(random_bytes(8));
        $sourceId = (string) random_int(1000000000, 1999999999);
        $db->executeStatement(
            "INSERT INTO bitrix_import_job (event_id, source_id, available_at) VALUES (?, ?, CURRENT_TIMESTAMP - INTERVAL '1 second')",
            [$eventId, $sourceId],
        );

        try {
            $this->runWorker($sourceId, new MockResponse('Unavailable', ['http_code' => 503]));
            $job = $this->job($db, $eventId);
            self::assertSame(1, $job['attempts']);
            self::assertNull($job['completed_at']);
            self::assertNull($job['lease_expires_at']);
            self::assertNotEmpty($job['last_error']);

            self::ensureKernelShutdown();
            self::bootKernel();
            $db = self::getContainer()->get(Connection::class);
            $db->executeStatement("UPDATE bitrix_import_job SET available_at = CURRENT_TIMESTAMP - INTERVAL '1 second' WHERE event_id = ?", [$eventId]);
            $this->runWorker($sourceId, new MockResponse(json_encode([
                'schemaVersion' => 2,
                'items' => [[
                    'sourceId' => $sourceId,
                    'sourceVersion' => 1,
                    'published' => true,
                    'startsAt' => '2026-12-15T18:00:00+03:00',
                    'timezone' => 'Europe/Moscow',
                    'capacity' => 100,
                    'translations' => ['ru' => ['title' => 'Delayed event', 'description' => '', 'programme' => null]],
                    'venue' => null,
                    'speakers' => [],
                ]],
            ], JSON_THROW_ON_ERROR)));

            self::assertSame('Delayed event', $db->fetchOne('SELECT title FROM event_content WHERE source_id = ?', [$sourceId]));
            $job = $this->job($db, $eventId);
            self::assertSame(2, $job['attempts']);
            self::assertNotNull($job['completed_at']);
            self::assertNull($job['last_error']);
        } finally {
            $db->delete('bitrix_import_job', ['event_id' => $eventId]);
            $db->delete('event_content', ['source_id' => $sourceId]);
        }
    }

    #[TestDox('Истёкшая аренда передаётся другому воркеру, а прежний не может завершить или изменить задание')]
    public function testExpiredLeaseIsReclaimedAndThePreviousWorkerCannotAcknowledgeIt(): void
    {
        self::bootKernel();
        $db = self::getContainer()->get(Connection::class);
        $queue = self::getContainer()->get(ImportJobQueue::class);
        $eventId = 'lease-'.bin2hex(random_bytes(8));
        $db->executeStatement(
            "INSERT INTO bitrix_import_job (event_id, source_id, available_at) VALUES (?, '987654321', CURRENT_TIMESTAMP - INTERVAL '1 day')",
            [$eventId],
        );

        try {
            $first = $queue->claim();
            self::assertIsArray($first);
            self::assertSame($eventId, $first['event_id']);
            self::assertSame(1, $first['attempts']);
            // No second worker may claim the same job while its lease is valid.
            self::assertFalse($queue->claim());

            $db->executeStatement(
                "UPDATE bitrix_import_job SET lease_expires_at = CURRENT_TIMESTAMP - INTERVAL '1 second' WHERE event_id = ?",
                [$eventId],
            );
            self::ensureKernelShutdown();
            self::bootKernel();
            $db = self::getContainer()->get(Connection::class);
            $queue = self::getContainer()->get(ImportJobQueue::class);
            $second = $queue->claim();
            self::assertIsArray($second);
            self::assertSame($eventId, $second['event_id']);
            self::assertSame(2, $second['attempts']);

            $queue->complete($eventId, $first['attempts']);
            $queue->retry($eventId, $first['attempts'], 'Late failure');
            $job = $this->job($db, $eventId);
            self::assertNull($job['completed_at']);
            self::assertNotNull($job['lease_expires_at']);
            self::assertNull($job['last_error']);

            $queue->complete($eventId, $second['attempts']);
            self::assertNotNull($this->job($db, $eventId)['completed_at']);
        } finally {
            $db->delete('bitrix_import_job', ['event_id' => $eventId]);
        }
    }

    private function runWorker(string $sourceId, MockResponse $response): void
    {
        $client = new MockHttpClient(static function (string $method, string $url) use ($sourceId, $response): MockResponse {
            self::assertSame('GET', $method);
            self::assertSame('https://bitrix.example.test/events?id='.$sourceId, $url);

            return $response;
        });
        $manager = self::getContainer()->get(EntityManagerInterface::class);
        self::getContainer()->set(SyncEvents::class, new SyncEvents(
            new BitrixEventSource($client, 'https://bitrix.example.test/events', 'integration-secret'),
            new ImportEvent($manager),
            $manager,
        ));
        $application = new Application(self::$kernel);
        self::assertTrue($application->has('app:events:import-work'), 'The durable import worker must be available');
        $tester = new CommandTester($application->find('app:events:import-work'));
        $tester->execute(['--once' => true]);
        $tester->assertCommandIsSuccessful();
    }

    private function job(Connection $db, string $eventId): array
    {
        $job = $db->fetchAssociative('SELECT * FROM bitrix_import_job WHERE event_id = ?', [$eventId]);
        self::assertIsArray($job);

        return $job;
    }
}
