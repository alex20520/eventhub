<?php

declare(strict_types=1);

namespace App\Tests\Event;

use App\Event\ImportEvent;
use App\Event\Integration\Bitrix\BitrixEventSource;
use App\Event\SyncEvents;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

#[TestDox('Очистка состояния SyncEvents после сбоя импорта')]
final class SyncFailureRecoveryTest extends KernelTestCase
{
    private Connection $connection;
    private EntityManagerInterface $manager;
    private string $prefix;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->connection = self::getContainer()->get(Connection::class);
        $this->manager = self::getContainer()->get(EntityManagerInterface::class);
        $this->prefix = 'test-fail-'.bin2hex(random_bytes(8));
    }

    protected function tearDown(): void
    {
        try {
            if ($this->connection->isTransactionActive()) {
                $this->connection->rollBack();
            }
            // No outer test transaction here: clean the committed rows directly.
            $this->connection->executeStatement(
                'DELETE FROM event_content WHERE source_id LIKE ?',
                [$this->prefix.'%'],
            );
        } finally {
            $this->manager->clear();
            self::ensureKernelShutdown();
        }
    }

    #[TestDox('Сбой откатывает транзакцию импорта: нет частичных записей и блокировок, следующий импорт успешен')]
    public function testFailureRollsBackImportTransactionAndNextImportSucceeds(): void
    {
        $goodId = $this->prefix.'-good';
        $badId = $this->prefix.'-bad';

        // A row committed before the failing batch: it must stay untouched and
        // must not be left locked by the failed import.
        $this->service([[
            $this->event($goodId, 1),
        ]])->sync();
        self::assertSame(1, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM event_content WHERE source_id = ?', [$goodId]));

        // The next batch carries a valid update of the good row plus an item
        // with a speaker name that passes validation but does not fit the
        // temporarily narrowed column: the flush fails with a real database
        // error while both rows are pending in the import transaction.
        $service = $this->service([
            [
                $this->event($goodId, 2),
                $this->event($badId, 3, ['speakers' => [[
                    'sourceId' => 'spk-fail', 'sourceVersion' => 1, 'position' => 0,
                    'name' => str_repeat('x', 200), 'bioRu' => null, 'bioEn' => null, 'photoUrl' => null,
                ]]]),
            ],
            [
                $this->event($goodId, 4),
                $this->event($badId, 5),
            ],
        ]);

        $this->connection->executeStatement('CREATE TEMP TABLE speaker (LIKE public.speaker INCLUDING ALL, CHECK (length(name) <= 16))');
        try {
            $service->sync();
            self::fail('Expected the oversized speaker name to fail the flush');
        } catch (\Doctrine\DBAL\Exception\DriverException $exception) {
            self::assertSame('23514', $exception->getSQLState());
            // The import error is propagated; the state must be clean now.
        } finally {
            $this->connection->executeStatement('DROP TABLE pg_temp.speaker');
        }

        // No partial records from the failed batch.
        self::assertSame(1, (int) $this->connection->fetchOne('SELECT source_version FROM event_content WHERE source_id = ?', [$goodId]));
        self::assertFalse($this->connection->fetchOne('SELECT 1 FROM event_content WHERE source_id = ?', [$badId]));

        // No transaction left open by the import.
        self::assertFalse($this->connection->isTransactionActive());

        // No held row locks: a FOR UPDATE probe must succeed immediately.
        $this->connection->executeStatement("SET lock_timeout = '2s'");
        try {
            $locked = $this->connection->fetchOne(
                'SELECT source_id FROM event_content WHERE source_id = ? FOR UPDATE',
                [$goodId],
            );
        } finally {
            $this->connection->executeStatement('RESET lock_timeout');
        }
        self::assertSame($goodId, $locked);

        // The next import in the same process succeeds on the same service.
        $result = $service->sync();
        self::assertSame(2, $result->total());
        self::assertSame(2, $result->applied);
        self::assertSame(4, (int) $this->connection->fetchOne('SELECT source_version FROM event_content WHERE source_id = ?', [$goodId]));
        self::assertSame(5, (int) $this->connection->fetchOne('SELECT source_version FROM event_content WHERE source_id = ?', [$badId]));
    }

    /** @param list<list<array<string, mixed>>> $payloads one payload per fetch */
    private function service(array $payloads): SyncEvents
    {
        $client = new MockHttpClient(static function () use (&$payloads): MockResponse {
            self::assertNotEmpty($payloads);

            return new MockResponse(json_encode(['schemaVersion' => 2, 'items' => array_shift($payloads)], JSON_THROW_ON_ERROR));
        });

        return new SyncEvents(
            new BitrixEventSource($client, 'https://bitrix.example.test/events', 'integration-secret'),
            new ImportEvent($this->manager),
            $this->manager,
        );
    }

    /** @param array<string, mixed> $overrides */
    private function event(string $sourceId, int $version, array $overrides = []): array
    {
        $item = [
            'sourceId' => $sourceId,
            'sourceVersion' => $version,
            'published' => true,
            'startsAt' => '2026-12-15T18:00:00+03:00',
            'timezone' => 'Europe/Moscow',
            'capacity' => 100,
            'format' => '',
            'cityCode' => '',
            'topicCode' => '',
            'priceAmountMinor' => null,
            'priceCurrency' => null,
            'registrationOpensAt' => null,
            'organizerId' => null,
            'coverImageUrl' => null,
            'translations' => [
                'ru' => ['title' => 'Failure test', 'description' => '', 'programme' => null],
            ],
            'venue' => null,
            'speakers' => [],
        ];

        foreach ($overrides as $key => $value) {
            $item[$key] = $value;
        }

        return $item;
    }
}
