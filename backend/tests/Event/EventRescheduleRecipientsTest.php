<?php

declare(strict_types=1);

namespace App\Tests\Event;

use App\Event\ImportEvent;
use App\Event\Integration\Bitrix\BitrixEventSource;
use App\Event\SyncEvents;
use App\Notification\EmailQueue;
use App\Tests\Registration\RegistrationFixtures;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * Covers task 4.2 only: the recipients of one accepted start-time move and the
 * durable `event_rescheduled` tasks written together with the import, using the
 * real database and the real EmailQueue of the container. Actual delivery,
 * leases and the rollout belong to 4.4; `event.lastReschedule` to 4.6.
 */
#[TestDox('Адресаты и задания писем о переносе мероприятия')]
final class EventRescheduleRecipientsTest extends KernelTestCase
{
    use RegistrationFixtures;

    private EntityManagerInterface $manager;
    private ImportEvent $import;
    private string $prefix;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->db = self::getContainer()->get(Connection::class);
        $this->manager = self::getContainer()->get(EntityManagerInterface::class);
        // The container wires the producer with the real EmailQueue, so the
        // tasks are written into the real email_delivery table and a rollback
        // has to remove them.
        $this->import = self::getContainer()->get(ImportEvent::class);
        $this->prefix = 'recipients-'.bin2hex(random_bytes(6));
        $this->db->beginTransaction();
    }

    protected function tearDown(): void
    {
        try {
            if ($this->db->isTransactionActive()) {
                $this->db->rollBack();
            }
        } finally {
            $this->manager->clear();
            self::ensureKernelShutdown();
        }
    }

    #[TestDox('Подтверждённое место и действующая неоплаченная бронь без аккаунта получают письмо о переносе')]
    public function testConfirmedSeatAndActiveUnpaidSeatWithoutAccountsReceiveTheLetter(): void
    {
        $sourceId = $this->prefix.'-active';
        $this->importVersion($sourceId, 1);
        $author = $this->seedUser('representative@example.org');

        // Colleagues registered before their first login: participant_id stays
        // null, which must not keep them out of the recipients.
        $confirmed = $this->seedSeat($sourceId, 'Alice@Example.org', $author);
        $unpaid = $this->seedSeat($sourceId, 'bob@example.org', $author, [
            'status' => 'pending_payment',
            'holdCreatedAt' => (new \DateTimeImmutable('-5 minutes'))->format('Y-m-d H:i:sP'),
            'holdExpiresAt' => (new \DateTimeImmutable('+10 minutes'))->format('Y-m-d H:i:sP'),
        ]);
        self::assertSame([$confirmed, $unpaid], $this->db->fetchFirstColumn(
            'SELECT id::text FROM registration WHERE event_id = ? ORDER BY normalized_email',
            [$sourceId],
        ));
        self::assertSame(2, (int) $this->db->fetchOne(
            'SELECT count(*) FROM registration WHERE event_id = ? AND participant_id IS NULL',
            [$sourceId],
        ), 'Места оформлены без привязки к аккаунту');

        self::assertSame(ImportEvent::APPLIED, $this->importVersion($sourceId, 2, [
            'startsAt' => '2026-12-18T20:00:00+03:00',
        ]));

        $jobs = $this->jobs($sourceId);
        self::assertSame(
            ['alice@example.org', 'bob@example.org'],
            array_column($jobs, 'recipient_email'),
            'Письмо получает каждый участник с действующим местом, в том числе без аккаунта',
        );
        self::assertSame(['pending', 'pending'], array_column($jobs, 'status'));
        self::assertSame(['event_rescheduled', 'event_rescheduled'], array_column($jobs, 'template'));
        self::assertGreaterThan(0, $jobs[0]['max_attempts'], 'Используется настроенная очередь, а не заглушка');
        self::assertNotContains('representative@example.org', array_column($jobs, 'recipient_email'));

        $rescheduleId = (string) $this->db->fetchOne(
            'SELECT reschedule_id::text FROM event_reschedule WHERE event_id = ? AND source_version = 2',
            [$sourceId],
        );
        self::assertNotSame('', $rescheduleId);

        foreach ($jobs as $job) {
            self::assertSame(
                ['event_id' => $sourceId, 'event_title' => 'Перенос', 'reschedule_id' => $rescheduleId,
                    'starts_at' => '2026-12-18T20:00:00+03:00', 'timezone' => 'Europe/Moscow'],
                $this->sortKeys($job['payload']),
                'Payload хранит снимок принятого переноса и ничего о группе или коллегах',
            );
            self::assertSame(
                'event-reschedule:'.$sourceId.':'.$rescheduleId.':'.$job['recipient_email'],
                $job['deduplication_key'],
            );
        }
    }

    #[TestDox('Отменённое, истёкшее и просроченное место и представитель без места писем не получают')]
    public function testCancelledExpiredLapsedSeatsAndRepresentativeWithoutSeatAreExcluded(): void
    {
        $sourceId = $this->prefix.'-excluded';
        $this->importVersion($sourceId, 1);
        $author = $this->seedUser('representative@example.org');

        $this->seedSeat($sourceId, 'active@example.org', $author);
        $this->seedSeat($sourceId, 'cancelled@example.org', $author, ['status' => 'cancelled']);
        $this->seedSeat($sourceId, 'expired@example.org', $author, [
            'status' => 'expired',
            'holdCreatedAt' => (new \DateTimeImmutable('-3 hours'))->format('Y-m-d H:i:sP'),
            'holdExpiresAt' => (new \DateTimeImmutable('-2 hours'))->format('Y-m-d H:i:sP'),
        ]);
        // The worker has not flipped the status yet, but the hold lapsed before
        // the move, so this seat must be excluded by the actual deadline.
        $this->seedSeat($sourceId, 'lapsed@example.org', $author, [
            'status' => 'pending_payment',
            'holdCreatedAt' => (new \DateTimeImmutable('-30 minutes'))->format('Y-m-d H:i:sP'),
            'holdExpiresAt' => (new \DateTimeImmutable('-15 minutes'))->format('Y-m-d H:i:sP'),
        ]);
        // The representative authored these seats but holds none of its own.
        self::assertSame(0, (int) $this->db->fetchOne(
            'SELECT count(*) FROM registration WHERE event_id = ? AND normalized_email = ?',
            [$sourceId, 'representative@example.org'],
        ), 'Представитель не занимает место сам');

        self::assertSame(ImportEvent::APPLIED, $this->importVersion($sourceId, 2, [
            'startsAt' => '2026-12-18T20:00:00+03:00',
        ]));

        self::assertSame(1, (int) $this->db->fetchOne('SELECT count(*) FROM event_reschedule WHERE event_id = ?', [$sourceId]));
        self::assertSame(
            ['active@example.org'],
            array_column($this->jobs($sourceId), 'recipient_email'),
            'Только действующее место получает письмо; отменённые, истёкшие и просроченные исключены',
        );
    }

    #[TestDox('Один нормализованный email получает одно задание на перенос')]
    public function testOneNormalizedEmailReceivesOneJobPerReschedule(): void
    {
        $sourceId = $this->prefix.'-distinct';
        $this->importVersion($sourceId, 1);
        $author = $this->seedUser('representative@example.org');

        $this->seedSeat($sourceId, 'Alice@Example.org', $author);
        // A cancelled duplicate of the same address stays in the table but must
        // neither add a second job nor a second recipient row.
        $this->seedSeat($sourceId, 'alice@example.org', $author, ['status' => 'cancelled']);

        self::assertSame(ImportEvent::APPLIED, $this->importVersion($sourceId, 2, [
            'startsAt' => '2026-12-18T20:00:00+03:00',
        ]));

        $jobs = $this->jobs($sourceId);
        self::assertCount(1, $jobs, 'На один нормализованный email — одно задание');
        self::assertSame('alice@example.org', $jobs[0]['recipient_email']);
        self::assertSame($this->rescheduleIds($sourceId), [$jobs[0]['payload']['reschedule_id']]);
    }

    #[TestDox('Два переноса дают по заданию на адресата, повтор не создаёт третье и сохраняет свои снимки')]
    public function testTwoMovesKeepTwoLettersAndARepeatAddsNothing(): void
    {
        $sourceId = $this->prefix.'-two-moves';
        $this->importVersion($sourceId, 1, ['title' => 'Первоначальное название']);
        $author = $this->seedUser('representative@example.org');
        $this->seedSeat($sourceId, 'alice@example.org', $author);

        self::assertSame(ImportEvent::APPLIED, $this->importVersion($sourceId, 2, [
            'startsAt' => '2026-12-18T20:00:00+03:00',
            'title' => 'Название после первого переноса',
        ]));
        self::assertSame(ImportEvent::APPLIED, $this->importVersion($sourceId, 3, [
            'startsAt' => '2026-12-20T09:30:00+05:00',
            'timezone' => 'Asia/Yekaterinburg',
            'title' => 'Название после второго переноса',
        ]));

        // Repeating the accepted version and a content-only change are not moves.
        self::assertSame(ImportEvent::STALE, $this->importVersion($sourceId, 3, [
            'startsAt' => '2026-12-25T09:30:00+05:00',
        ]));
        self::assertSame(ImportEvent::APPLIED, $this->importVersion($sourceId, 4, [
            'startsAt' => '2026-12-20T09:30:00+05:00',
            'timezone' => 'Asia/Yekaterinburg',
            'title' => 'Название после правки контента',
        ]));

        $jobs = $this->jobs($sourceId);
        self::assertCount(2, $jobs, 'Два переноса — два задания; повтор и правка контента не создают третье');
        self::assertSame(
            ['Название после первого переноса', 'Название после второго переноса'],
            array_column(array_column($jobs, 'payload'), 'event_title'),
            'Каждое задание хранит название своего принятого снимка',
        );
        self::assertSame(
            ['2026-12-18T20:00:00+03:00', '2026-12-20T09:30:00+05:00'],
            array_column(array_column($jobs, 'payload'), 'starts_at'),
            'Дата и offset берутся из конкретного принятого переноса',
        );
        self::assertSame(
            ['Europe/Moscow', 'Asia/Yekaterinburg'],
            array_column(array_column($jobs, 'payload'), 'timezone'),
        );
        self::assertSame($this->rescheduleIds($sourceId), array_column(array_column($jobs, 'payload'), 'reschedule_id'));

        // A later content import keeps both letters untouched.
        self::assertSame(0, (int) $this->db->fetchOne(
            'SELECT count(*) FROM email_delivery WHERE deduplication_key LIKE ? AND payload::text LIKE ?',
            ['event-reschedule:'.$sourceId.':%', '%Название после правки контента%'],
        ), 'Задания не переписываются последующим импортом');

        // Re-enqueueing the very same business task through the existing queue
        // is a no-op: its unique deduplication key already describes it, so the
        // import neither adds a third letter nor fails.
        self::getContainer()->get(EmailQueue::class)->enqueue(
            $jobs[0]['deduplication_key'],
            $jobs[0]['recipient_email'],
            'event_rescheduled',
            $jobs[0]['payload'],
        );
        self::assertCount(2, $this->jobs($sourceId), 'Повторная постановка того же задания не создаёт третье');
    }

    #[TestDox('Откат пачки не оставляет заданий, а следующий импорт ставит их заново с прежней конфигурацией очереди')]
    public function testBatchRollbackLeavesNoJobsAndTheNextImportStillEnqueues(): void
    {
        $movingId = $this->prefix.'-batch-moving';
        $failingId = $this->prefix.'-batch-failing';
        $author = $this->seedUser('representative@example.org');

        $service = $this->service([
            // A baseline without any move.
            [
                $this->snapshot($movingId, 1),
                $this->snapshot($failingId, 1),
            ],
            // The batch moves the first event and fails on the second one.
            [
                $this->snapshot($movingId, 2, ['startsAt' => '2026-12-18T20:00:00+03:00']),
                $this->snapshot($failingId, 2, ['speakers' => [[
                    'sourceId' => 'spk-batch-failing', 'sourceVersion' => 1, 'position' => 0,
                    'name' => str_repeat('x', 200), 'bioRu' => null, 'bioEn' => null, 'photoUrl' => null,
                ]]]),
            ],
            // The same move in the next, successful import.
            [
                $this->snapshot($movingId, 2, ['startsAt' => '2026-12-18T20:00:00+03:00']),
            ],
        ]);
        self::assertSame(2, $service->sync()->applied);
        $this->seedSeat($movingId, 'alice@example.org', $author);

        // The narrowing temporary speaker table rejects the long speaker name
        // after the move and its tasks are already written in the batch.
        $this->db->executeStatement('CREATE TEMP TABLE speaker (LIKE public.speaker INCLUDING ALL, CHECK (length(name) <= 16))');
        try {
            $service->sync();
            self::fail('Снимок со слишком длинным именем спикера должен ломать flush');
        } catch (\Doctrine\DBAL\Exception\DriverException) {
            self::addToAssertionCount(1);
        } finally {
            $this->db->executeStatement('DROP TABLE pg_temp.speaker');
        }

        self::assertSame([], $this->jobs($movingId), 'Откат пачки удаляет и задания писем');
        self::assertSame(0, (int) $this->db->fetchOne('SELECT count(*) FROM event_reschedule WHERE event_id = ?', [$movingId]));
        self::assertSame(1, (int) $this->db->fetchOne('SELECT source_version FROM event_content WHERE source_id = ?', [$movingId]));

        // After the reset the rebuilt importer must keep the configured queue:
        // a control task written through the container's EmailQueue has the same
        // attempt limit as the jobs of the next import.
        self::getContainer()->get(EmailQueue::class)->enqueue('control:'.$this->prefix, 'control@example.org', 'login_code', ['code' => 'x']);
        $configuredAttempts = (int) $this->db->fetchOne(
            'SELECT max_attempts FROM email_delivery WHERE deduplication_key = ?',
            ['control:'.$this->prefix],
        );

        self::assertSame(1, $service->sync()->applied);
        self::assertCount(1, $this->rescheduleIds($movingId));        $jobs = $this->jobs($movingId);
        self::assertCount(1, $jobs, 'Следующий успешный импорт создаёт задание заново, без дублей');
        self::assertSame('alice@example.org', $jobs[0]['recipient_email']);
        self::assertSame('2026-12-18T20:00:00+03:00', $jobs[0]['payload']['starts_at']);
        self::assertSame($configuredAttempts, $jobs[0]['max_attempts'], 'После reset сохраняется конфигурация DELIVERY_ATTEMPTS');
        self::assertSame(1, (int) $this->db->fetchOne(
            'SELECT count(*) FROM event_reschedule WHERE event_id = ?',
            [$movingId],
        ));
    }

    /** @param array<string, mixed> $overrides */
    private function importVersion(string $sourceId, int $version, array $overrides = []): string
    {
        $result = $this->import->apply($this->snapshot($sourceId, $version, $overrides));
        $this->manager->flush();
        $this->manager->clear();

        return $result;
    }

    /**
     * @param array<string, mixed> $overrides
     *
     * @return array<string, mixed>
     */
    private function snapshot(string $sourceId, int $version, array $overrides = []): array
    {
        $title = $overrides['title'] ?? 'Перенос';
        unset($overrides['title']);

        return array_replace([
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
                'ru' => ['title' => $title, 'description' => '', 'programme' => null],
            ],
            'venue' => null,
            'speakers' => [],
        ], $overrides);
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
            $this->import,
            $this->manager,
        );
    }

    /** @return list<array<string, mixed>> */
    private function jobs(string $eventId): array
    {
        $rows = $this->db->fetchAllAssociative(
            'SELECT e.deduplication_key, e.recipient_email, e.template, e.status, e.max_attempts, e.payload::text AS payload
             FROM email_delivery e
             LEFT JOIN event_reschedule r ON r.reschedule_id::text = e.payload->>\'reschedule_id\'
             WHERE e.deduplication_key LIKE ?
             ORDER BY e.recipient_email, r.source_version',
            ['event-reschedule:'.$eventId.':%'],
        );

        return array_map(
            static function (array $row): array {
                $row['max_attempts'] = (int) $row['max_attempts'];
                $row['payload'] = json_decode((string) $row['payload'], true, 512, JSON_THROW_ON_ERROR);

                return $row;
            },
            $rows,
        );
    }

    /** @return list<string> */
    private function rescheduleIds(string $eventId): array
    {
        return $this->db->fetchFirstColumn(
            'SELECT reschedule_id::text FROM event_reschedule WHERE event_id = ? ORDER BY source_version',
            [$eventId],
        );
    }

    /**
     * @param array<string, mixed> $payload
     *
     * @return array<string, mixed>
     */
    private function sortKeys(array $payload): array
    {
        ksort($payload);

        return $payload;
    }
}
