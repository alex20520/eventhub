<?php

declare(strict_types=1);

namespace App\Tests\Event;

use App\Command\SyncEventsCommand;
use App\Event\GetEvent;
use App\Event\Integration\Bitrix\BitrixEventSource;
use App\Event\Repository\EventRepository;
use App\Event\SyncEvents;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

#[TestDox('Сценарии импорта мероприятий через ORM и PostgreSQL')]
final class EventWorkflowsTest extends KernelTestCase
{
    private Connection $connection;
    private GetEvent $getEvent;
    private string $sourceId;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->connection = self::getContainer()->get(Connection::class);
        $this->getEvent = self::getContainer()->get(GetEvent::class);
        $this->sourceId = 'test-sync-'.bin2hex(random_bytes(8));
        $this->connection->beginTransaction();
    }

    protected function tearDown(): void
    {
        try {
            if (isset($this->connection) && $this->connection->isTransactionActive()) {
                $this->connection->rollBack();
            }
        } finally {
            parent::tearDown();
        }
    }

    #[TestDox('Импорт сохраняет поля в БД, а повторный импорт обновляет событие по sourceId')]
    public function testImportAndReadPreserveContentAndUpdateBySourceId(): void
    {
        self::assertNull($this->getEvent->get($this->sourceId));
        $item = $this->event();
        self::assertSame(1, $this->sync([$item])->sync());
        self::getContainer()->get(EntityManagerInterface::class)->clear();

        $event = $this->getEvent->get($this->sourceId);
        self::assertNotNull($event);
        self::assertSame($this->sourceId, $event->sourceId);
        self::assertSame('Meetup', $event->title);
        self::assertSame('', $event->description);
        self::assertSame(strtotime($item['startsAt']), $event->startsAt->getTimestamp());
        self::assertSame('Europe/Moscow', $event->timezone);
        self::assertSame(100, $event->capacity);

        self::assertSame(1, $this->sync([$this->event(['title' => 'Updated', 'capacity' => 80])])->sync());
        self::getContainer()->get(EntityManagerInterface::class)->clear();
        self::assertSame('Updated', $this->getEvent->get($this->sourceId)?->title);
        self::assertSame(80, $this->getEvent->get($this->sourceId)?->capacity);
    }

    #[TestDox('Один невалидный элемент отклоняет весь набор и сохраняет прежний контент')]
    public function testInvalidBatchPreservesPreviouslyImportedContent(): void
    {
        $this->sync([$this->event()])->sync();

        try {
            $this->sync([
                $this->event(['title' => 'Must not be saved']),
                $this->event(['sourceId' => $this->sourceId.'-invalid', 'capacity' => -1]),
            ])->sync();
            self::fail('Invalid content must reject the complete batch');
        } catch (\UnexpectedValueException) {
            self::assertSame('Meetup', $this->getEvent->get($this->sourceId)?->title);
            self::assertNull($this->getEvent->get($this->sourceId.'-invalid'));
        }
    }

    #[TestDox('Ошибка БД откатывает вставки и изменения; следующий импорт работает после сброса EntityManager')]
    public function testDatabaseFailureRollsBackEarlierUpdatesInTheBatch(): void
    {
        $this->sync([$this->event()])->sync();

        try {
            $this->sync([
                $this->event(['title' => 'Must be rolled back']),
                $this->event(['sourceId' => $this->sourceId.'-before-overflow']),
                // Valid PHP integer, but outside PostgreSQL INTEGER storage range.
                $this->event(['sourceId' => $this->sourceId.'-overflow', 'capacity' => PHP_INT_MAX]),
            ])->sync();
            self::fail('A failed write must reject the complete batch');
        } catch (Exception) {
            self::assertSame('Meetup', $this->getEvent->get($this->sourceId)?->title);
            self::assertNull($this->getEvent->get($this->sourceId.'-before-overflow'));
            self::assertNull($this->getEvent->get($this->sourceId.'-overflow'));
            self::assertSame(1, $this->sync([$this->event(['title' => 'Recovered'])])->sync());
            self::getContainer()->get(EntityManagerInterface::class)->clear();
            self::assertSame('Recovered', $this->getEvent->get($this->sourceId)?->title);
        }
    }

    #[TestDox('Повторяющийся sourceId внутри набора создаёт одну запись с последними данными')]
    public function testRepeatedSourceIdInOneBatchUsesTheLastContent(): void
    {
        self::assertSame(2, $this->sync([
            $this->event(['title' => 'First']),
            $this->event(['title' => 'Last']),
        ])->sync());
        self::getContainer()->get(EntityManagerInterface::class)->clear();

        self::assertSame('Last', $this->getEvent->get($this->sourceId)?->title);
        self::assertSame(1, self::getContainer()->get(EventRepository::class)->count(['sourceId' => $this->sourceId]));
    }

    #[TestDox('Неподдерживаемая версия ответа Битрикса отклоняется исключением')]
    public function testUnsupportedSourceEnvelopeIsRejected(): void
    {
        $this->expectException(\UnexpectedValueException::class);
        $this->service(new MockHttpClient(new MockResponse('{"schemaVersion":2,"items":[]}')))->sync();
    }

    #[TestDox('Команда импорта возвращает код 0, число событий и сохраняет контент')]
    public function testCommandReportsImportedCount(): void
    {
        $tester = new CommandTester(new SyncEventsCommand($this->sync([$this->event()])));

        self::assertSame(Command::SUCCESS, $tester->execute([]));
        self::assertStringContainsString('Imported events: 1', $tester->getDisplay());
        self::assertSame('Meetup', $this->getEvent->get($this->sourceId)?->title);
    }

    #[TestDox('При HTTP 500 источника команда возвращает код 1 без утечки тела ответа и секрета')]
    public function testCommandReportsSourceFailureWithoutLeakingDetails(): void
    {
        $client = new MockHttpClient(new MockResponse('private source response', ['http_code' => 500]));
        $tester = new CommandTester(new SyncEventsCommand($this->service($client)));

        self::assertSame(Command::FAILURE, $tester->execute([]));
        self::assertStringContainsString('Previous content preserved', $tester->getDisplay());
        self::assertStringNotContainsString('private source response', $tester->getDisplay());
        self::assertStringNotContainsString('integration-secret', $tester->getDisplay());
        self::assertNull($this->getEvent->get($this->sourceId));
    }

    private function event(array $overrides = []): array
    {
        return array_replace([
            'sourceId' => $this->sourceId,
            'title' => 'Meetup',
            'description' => '',
            'startsAt' => '2026-12-15T18:00:00+03:00',
            'timezone' => 'Europe/Moscow',
            'capacity' => 100,
        ], $overrides);
    }

    private function sync(array $items): SyncEvents
    {
        return $this->service(new MockHttpClient(function (string $method, string $url, array $options) use ($items): MockResponse {
            self::assertSame('GET', $method);
            self::assertSame('https://bitrix.example.test/events', $url);
            self::assertContains('X-Integration-Secret: integration-secret', $options['headers']);
            // Only the enclosing test transaction exists during the HTTP request.
            self::assertSame(1, $this->connection->getTransactionNestingLevel());

            return new MockResponse(json_encode(['schemaVersion' => 1, 'items' => $items], JSON_THROW_ON_ERROR));
        }));
    }

    private function service(MockHttpClient $client): SyncEvents
    {
        return new SyncEvents(
            new BitrixEventSource($client, 'https://bitrix.example.test/events', 'integration-secret'),
            self::getContainer()->get(EventRepository::class),
            self::getContainer()->get(EntityManagerInterface::class),
            self::getContainer()->get(ManagerRegistry::class),
        );
    }
}
