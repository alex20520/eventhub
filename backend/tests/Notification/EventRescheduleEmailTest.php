<?php

declare(strict_types=1);

namespace App\Tests\Notification;

use App\Notification\DeliverEmail;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\Email;

#[TestDox('Письмо о переносе мероприятия')]
final class EventRescheduleEmailTest extends KernelTestCase
{
    private const RESCHEDULE_ID = '2f5b0f0e-6a08-4c67-9f16-1c93d7f4a9b0';

    private Connection $db;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->db = self::getContainer()->get(Connection::class);
        $this->db->beginTransaction();
        // Claims are ordered by available_at, so only this test's jobs may be visible.
        $this->db->executeStatement('DELETE FROM email_delivery');
    }

    protected function tearDown(): void
    {
        $this->db->rollBack();
        parent::tearDown();
    }

    #[TestDox('Письмо берёт название, новую дату и явный IANA-пояс из сохранённого снимка переноса')]
    public function testLetterUsesStoredSnapshotAndCleansSentPayload(): void
    {
        $deliveryId = $this->enqueue('alice@example.org', $this->payload(
            eventTitle: 'EventHub meetup',
            startsAt: '2030-05-04T12:30:00+00:00',
            timezone: 'Europe/Moscow',
        ));

        $sent = [];
        $mailer = self::createMock(MailerInterface::class);
        $mailer->expects(self::once())->method('send')->willReturnCallback(
            static function (Email $email) use (&$sent): void {
                $sent[] = $email;
            },
        );

        self::assertTrue((new DeliverEmail($this->db, $mailer, codeAttempts: 2))->deliverNext());

        $letter = $sent[0];
        self::assertSame('Перенос мероприятия «EventHub meetup»', $letter->getSubject());
        self::assertSame('alice@example.org', $letter->getTo()[0]->getAddress());
        $text = (string) $letter->getTextBody();
        self::assertStringContainsString('EventHub meetup', $text);
        self::assertStringContainsString('Новое начало — 4 мая 2030 года в 15:30', $text);
        self::assertStringContainsString('Europe/Moscow', $text);
        self::assertStringContainsString('+03:00', $text);

        $row = $this->db->fetchAssociative('SELECT status, payload, last_error FROM email_delivery WHERE id = ?', [$deliveryId]);
        self::assertSame('sent', $row['status']);
        self::assertSame('{}', $row['payload']);
        self::assertNull($row['last_error']);
    }

    #[TestDox('Два отложенных письма сохраняют даты своих переносов, а не текущее состояние события')]
    public function testTwoDeferredLettersKeepTheirOwnRescheduleSnapshots(): void
    {
        // No event_content row exists for these ids: delivery must use only the
        // stored payload of each concrete move, even after the event was updated.
        $first = $this->enqueue('alice@example.org', $this->payload(
            eventId: 'event-42',
            eventTitle: 'EventHub meetup',
            startsAt: '2030-05-04T12:30:00+00:00',
            timezone: 'Asia/Vladivostok',
        ));
        $second = $this->enqueue('bob@example.org', $this->payload(
            eventId: 'event-42',
            rescheduleId: '8c1f4f4b-1e0b-4f3f-9d6a-5a7f0c2d3e4f',
            eventTitle: 'EventHub meetup second move',
            startsAt: '2030-06-11T06:00:00+00:00',
            timezone: 'Europe/Moscow',
        ));
        self::assertSame(0, (int) $this->db->fetchOne("SELECT count(*) FROM event_content WHERE source_id = 'event-42'"));

        $byRecipient = [];
        $mailer = self::createMock(MailerInterface::class);
        $mailer->expects(self::exactly(2))->method('send')->willReturnCallback(
            static function (Email $email) use (&$byRecipient): void {
                $byRecipient[$email->getTo()[0]->getAddress()] = (string) $email->getTextBody();
            },
        );

        $worker = new DeliverEmail($this->db, $mailer, codeAttempts: 2);
        self::assertTrue($worker->deliverNext());
        self::assertTrue($worker->deliverNext());
        self::assertFalse($worker->deliverNext());

        self::assertStringContainsString('EventHub meetup', $byRecipient['alice@example.org']);
        self::assertStringContainsString('4 мая 2030 года в 22:30', $byRecipient['alice@example.org']);
        self::assertStringContainsString('Asia/Vladivostok', $byRecipient['alice@example.org']);
        self::assertStringContainsString('+10:00', $byRecipient['alice@example.org']);
        self::assertStringNotContainsString('11 июня', $byRecipient['alice@example.org']);

        self::assertStringContainsString('EventHub meetup second move', $byRecipient['bob@example.org']);
        self::assertStringContainsString('11 июня 2030 года в 09:00', $byRecipient['bob@example.org']);
        self::assertStringContainsString('Europe/Moscow', $byRecipient['bob@example.org']);
        self::assertStringContainsString('+03:00', $byRecipient['bob@example.org']);
        self::assertStringNotContainsString('4 мая', $byRecipient['bob@example.org']);

        self::assertSame(2, (int) $this->db->fetchOne("SELECT count(*) FROM email_delivery WHERE status = 'sent' AND payload::text = '{}'"));
        self::assertSame(
            ['sent', 'sent'],
            $this->db->fetchFirstColumn('SELECT status FROM email_delivery WHERE id IN (?, ?) ORDER BY id', [$first, $second]),
        );
    }

    #[TestDox('Пояс сервера по умолчанию не влияет на время в письме')]
    public function testServerDefaultTimezoneDoesNotChangeTheLetter(): void
    {
        $payload = $this->payload(
            eventTitle: 'EventHub meetup',
            startsAt: '2030-05-04T12:30:00+00:00',
            timezone: 'Asia/Vladivostok',
        );
        $this->enqueue('alice@example.org', $payload);
        $this->enqueue('bob@example.org', $payload);

        $bodies = [];
        $mailer = self::createMock(MailerInterface::class);
        $mailer->expects(self::exactly(2))->method('send')->willReturnCallback(
            static function (Email $email) use (&$bodies): void {
                $bodies[] = (string) $email->getTextBody();
            },
        );

        $previousTimezone = date_default_timezone_get();
        try {
            date_default_timezone_set('UTC');
            $worker = new DeliverEmail($this->db, $mailer, codeAttempts: 2);
            self::assertTrue($worker->deliverNext());

            // UTC+14 would shift the text if delivery used the server timezone.
            date_default_timezone_set('Pacific/Kiritimati');
            self::assertTrue($worker->deliverNext());
        } finally {
            date_default_timezone_set($previousTimezone);
        }

        self::assertCount(2, $bodies);
        self::assertSame($bodies[0], $bodies[1]);
        self::assertStringContainsString('4 мая 2030 года в 22:30', $bodies[0]);
        self::assertStringContainsString('Asia/Vladivostok', $bodies[0]);
        self::assertStringContainsString('+10:00', $bodies[0]);
    }

    #[\PHPUnit\Framework\Attributes\TestDox('Неверный payload не отправляется, очищается и оставляет диагностику')]
    #[DataProvider('invalidPayloadProvider')]
    public function testInvalidPayloadIsNotSentAndIsCleanedUp(string $reason, array $payload): void
    {
        $deliveryId = $this->enqueue('alice@example.org', $payload);

        $mailer = self::createMock(MailerInterface::class);
        $mailer->expects(self::never())->method('send');

        self::assertTrue((new DeliverEmail($this->db, $mailer, codeAttempts: 2))->deliverNext(), $reason);

        $row = $this->db->fetchAssociative('SELECT status, payload, last_error FROM email_delivery WHERE id = ?', [$deliveryId]);
        self::assertSame('failed', $row['status'], $reason);
        self::assertSame('{}', $row['payload'], $reason);
        self::assertSame('Invalid event reschedule email payload.', $row['last_error'], $reason);
    }

    public static function invalidPayloadProvider(): iterable
    {
        yield 'нет названия события' => ['missing event_title', [
            'event_id' => 'event-42',
            'reschedule_id' => self::RESCHEDULE_ID,
            'starts_at' => '2030-05-04T12:30:00+00:00',
            'timezone' => 'Europe/Moscow',
        ]];
        yield 'пустое название события' => ['empty event_title', [
            'event_id' => 'event-42',
            'reschedule_id' => self::RESCHEDULE_ID,
            'event_title' => '',
            'starts_at' => '2030-05-04T12:30:00+00:00',
            'timezone' => 'Europe/Moscow',
        ]];
        yield 'числовой event_id' => ['numeric event_id', [
            'event_id' => 42,
            'reschedule_id' => self::RESCHEDULE_ID,
            'event_title' => 'EventHub meetup',
            'starts_at' => '2030-05-04T12:30:00+00:00',
            'timezone' => 'Europe/Moscow',
        ]];
        yield 'reschedule_id не UUID' => ['reschedule_id is not a UUID', [
            'event_id' => 'event-42',
            'reschedule_id' => 'event-42-1',
            'event_title' => 'EventHub meetup',
            'starts_at' => '2030-05-04T12:30:00+00:00',
            'timezone' => 'Europe/Moscow',
        ]];
        yield 'относительная дата' => ['relative starts_at', [
            'event_id' => 'event-42',
            'reschedule_id' => self::RESCHEDULE_ID,
            'event_title' => 'EventHub meetup',
            'starts_at' => 'tomorrow',
            'timezone' => 'Europe/Moscow',
        ]];
        yield 'дата без явного смещения' => ['starts_at without offset', [
            'event_id' => 'event-42',
            'reschedule_id' => self::RESCHEDULE_ID,
            'event_title' => 'EventHub meetup',
            'starts_at' => '2030-05-04 12:30:00',
            'timezone' => 'Europe/Moscow',
        ]];
        yield 'несуществующая дата' => ['impossible calendar date', [
            'event_id' => 'event-42',
            'reschedule_id' => self::RESCHEDULE_ID,
            'event_title' => 'EventHub meetup',
            'starts_at' => '2030-02-30T12:30:00+03:00',
            'timezone' => 'Europe/Moscow',
        ]];
        yield 'слово вместо смещения' => ['starts_at offset written as a word', [
            'event_id' => 'event-42',
            'reschedule_id' => self::RESCHEDULE_ID,
            'event_title' => 'EventHub meetup',
            'starts_at' => '2030-05-04T12:30:00UTC',
            'timezone' => 'Europe/Moscow',
        ]];
        yield 'смещение вне диапазона' => ['starts_at offset out of range', [
            'event_id' => 'event-42',
            'reschedule_id' => self::RESCHEDULE_ID,
            'event_title' => 'EventHub meetup',
            'starts_at' => '2030-05-04T12:30:00+99:99',
            'timezone' => 'Europe/Moscow',
        ]];
        yield 'нулевой байт в дате' => ['starts_at contains a null byte', [
            'event_id' => 'event-42',
            'reschedule_id' => self::RESCHEDULE_ID,
            'event_title' => 'EventHub meetup',
            'starts_at' => "2030-05-04T12:30:00+00:00\0",
            'timezone' => 'Europe/Moscow',
        ]];
        yield 'не IANA-пояс' => ['timezone is not an IANA identifier', [
            'event_id' => 'event-42',
            'reschedule_id' => self::RESCHEDULE_ID,
            'event_title' => 'EventHub meetup',
            'starts_at' => '2030-05-04T12:30:00+00:00',
            'timezone' => 'MSK',
        ]];
        yield 'смещение вместо пояса' => ['timezone is an offset', [
            'event_id' => 'event-42',
            'reschedule_id' => self::RESCHEDULE_ID,
            'event_title' => 'EventHub meetup',
            'starts_at' => '2030-05-04T12:30:00+00:00',
            'timezone' => '+03:00',
        ]];
        yield 'timezone не строка' => ['timezone is not a string', [
            'event_id' => 'event-42',
            'reschedule_id' => self::RESCHEDULE_ID,
            'event_title' => 'EventHub meetup',
            'starts_at' => '2030-05-04T12:30:00+00:00',
            'timezone' => ['Europe/Moscow'],
        ]];
    }

    #[TestDox('Сбой SMTP оставляет payload переноса и прежний путь повторов')]
    public function testSmtpFailureKeepsPayloadForRetry(): void
    {
        $deliveryId = $this->enqueue('alice@example.org', $this->payload(
            eventTitle: 'EventHub meetup',
            startsAt: '2030-05-04T12:30:00+00:00',
            timezone: 'Europe/Moscow',
        ));

        $attempts = 0;
        $mailer = self::createMock(MailerInterface::class);
        $mailer->expects(self::exactly(2))->method('send')->willReturnCallback(
            static function (Email $email) use (&$attempts): void {
                ++$attempts;
                if (1 === $attempts) {
                    throw new \RuntimeException('SMTP unavailable');
                }
            },
        );

        $worker = new DeliverEmail($this->db, $mailer, codeAttempts: 2, retryDelaySeconds: 0);
        self::assertTrue($worker->deliverNext());

        $row = $this->db->fetchAssociative('SELECT status, attempts, payload, lease_expires_at FROM email_delivery WHERE id = ?', [$deliveryId]);
        self::assertSame('pending', $row['status']);
        self::assertSame(1, $row['attempts']);
        self::assertNotSame('{}', $row['payload']);
        self::assertNull($row['lease_expires_at']);

        self::assertTrue((new DeliverEmail($this->db, $mailer, codeAttempts: 2, retryDelaySeconds: 0))->deliverNext());
        self::assertSame('sent', $this->db->fetchOne('SELECT status FROM email_delivery WHERE id = ?', [$deliveryId]));
        self::assertSame('{}', $this->db->fetchOne('SELECT payload FROM email_delivery WHERE id = ?', [$deliveryId]));
    }

    /** @return array<string, string|int> */
    private function payload(
        string $eventTitle,
        string $startsAt,
        string $timezone,
        string $eventId = 'event-42',
        string $rescheduleId = self::RESCHEDULE_ID,
    ): array {
        return [
            'event_id' => $eventId,
            'reschedule_id' => $rescheduleId,
            'event_title' => $eventTitle,
            'starts_at' => $startsAt,
            'timezone' => $timezone,
        ];
    }

    /** @param array<string, mixed> $payload */
    private function enqueue(string $recipientEmail, array $payload): string
    {
        return (string) $this->db->fetchOne(
            "INSERT INTO email_delivery (id, deduplication_key, recipient_email, template, payload, attempts, max_attempts, available_at)
             VALUES (gen_random_uuid(), :dedup, :recipient, 'event_rescheduled', :payload, 0, 3, to_timestamp(0))
             RETURNING id",
            [
                'dedup' => 'event-rescheduled:'.$recipientEmail.':'.bin2hex(random_bytes(6)),
                'recipient' => $recipientEmail,
                'payload' => json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
            ],
        );
    }
}
