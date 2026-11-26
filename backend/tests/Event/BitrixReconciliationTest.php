<?php

declare(strict_types=1);

namespace App\Tests\Event;

use App\Event\ImportEvent;
use App\Event\Integration\Bitrix\BitrixEventSource;
use App\Event\SyncEvents;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

#[TestDox('Сверка известных событий с источником Битрикса')]
final class BitrixReconciliationTest extends KernelTestCase
{
    #[TestDox('Сверка уточняет пропущенные события по ID и сохраняет прежние данные при недоступности источника')]
    public function testReconciliationReadsExplicitStateForOmittedKnownEvents(): void
    {
        self::bootKernel();
        $db = self::getContainer()->get(Connection::class);
        $removed = '2100000001';
        $unavailable = '2100000002';
        $changed = '2100000003';
        $known = $db->fetchFirstColumn('SELECT source_id FROM event_content');
        foreach ([$removed, $unavailable, $changed] as $id) {
            $db->executeStatement(
                "INSERT INTO event_content (source_id, source_version, title, description, starts_at, timezone, capacity, published)
                 VALUES (?, 1, 'Previous title', '', CURRENT_TIMESTAMP, 'UTC', 100, true)",
                [$id],
            );
        }

        try {
            $requested = [];
            $client = new MockHttpClient(function (string $method, string $url) use ($removed, $unavailable, $changed, $known, &$requested): MockResponse {
                parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
                $id = $query['id'] ?? null;
                if (null === $id) {
                    $items = array_map(fn (string $id): array => $this->snapshot($id, 0, true), $known);
                    $items[] = $this->snapshot($changed, 2, true);

                    return $this->response($items);
                }

                $requested[] = $id;
                if ($unavailable === $id) {
                    return new MockResponse('Unavailable', ['http_code' => 503]);
                }
                self::assertSame($removed, $id);

                return $this->response([$this->snapshot($removed, 2, false)]);
            });
            $manager = self::getContainer()->get(EntityManagerInterface::class);
            self::getContainer()->set(SyncEvents::class, new SyncEvents(
                new BitrixEventSource($client, 'https://bitrix.example.test/events', 'integration-secret'),
                new ImportEvent($manager),
                $manager,
            ));
            $application = new Application(self::$kernel);
            self::assertTrue($application->has('app:events:reconcile'), 'A reconciliation cycle must be available');
            $tester = new CommandTester($application->find('app:events:reconcile'));
            self::assertSame(1, $tester->execute(['--once' => true]));

            sort($requested);
            self::assertSame([$removed, $unavailable], $requested);
            self::assertFalse($db->fetchOne('SELECT published FROM event_content WHERE source_id = ?', [$removed]));
            self::assertTrue($db->fetchOne('SELECT published FROM event_content WHERE source_id = ?', [$unavailable]));
            self::assertSame('Previous title', $db->fetchOne('SELECT title FROM event_content WHERE source_id = ?', [$unavailable]));
            self::assertSame('Latest title', $db->fetchOne('SELECT title FROM event_content WHERE source_id = ?', [$changed]));
        } finally {
            foreach ([$removed, $unavailable, $changed] as $id) {
                $db->delete('event_content', ['source_id' => $id]);
            }
        }
    }

    private function snapshot(string $sourceId, int $sourceVersion, bool $published): array
    {
        return [
            'sourceId' => $sourceId,
            'sourceVersion' => $sourceVersion,
            'published' => $published,
            'startsAt' => '2026-12-15T18:00:00+03:00',
            'timezone' => 'Europe/Moscow',
            'capacity' => 100,
            'translations' => ['ru' => ['title' => 'Latest title', 'description' => '', 'programme' => null]],
            'venue' => null,
            'speakers' => [],
        ];
    }

    private function response(array $items): MockResponse
    {
        return new MockResponse(json_encode(['schemaVersion' => 2, 'items' => $items], JSON_THROW_ON_ERROR));
    }
}
