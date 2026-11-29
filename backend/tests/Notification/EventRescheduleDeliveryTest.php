<?php

declare(strict_types=1);

namespace App\Tests\Notification;

use App\Notification\DeliverEmail;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\Email;

/**
 * Restart and bounded-retry behaviour of the existing `email_delivery` queue for
 * the `event_rescheduled` template: the lease hides a job from a second worker,
 * an expired lease lets a new worker process continue the same saved job, and
 * the attempt limit ends the job with diagnostics and payload cleanup.
 *
 * Every worker in these tests is a new `DeliverEmail` instance, which models a
 * restarted process: it reads the job back from PostgreSQL and keeps no state in
 * memory. A crashed worker is modelled by a stored lease, so no test waits for
 * wall-clock time.
 */
#[TestDox('Доставка письма о переносе после перезапуска обработчика')]
final class EventRescheduleDeliveryTest extends KernelTestCase
{
    private const RESCHEDULE_ID = '2f5b0f0e-6a08-4c67-9f16-1c93d7f4a9b0';

    /** The deduplication key the import writes for one move and one address. */
    private const DEDUPLICATION_KEY = 'event-reschedule:event-42:2f5b0f0e-6a08-4c67-9f16-1c93d7f4a9b0:alice@example.org';

    private const RECIPIENT_EMAIL = 'alice@example.org';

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

    #[TestDox('Активный временный захват не отдаёт задание второму обработчику')]
    public function testActiveLeaseHidesTheJobFromASecondWorker(): void
    {
        // A worker claimed the job and stopped before its attempt finished, so
        // its lease is still running.
        $deliveryId = $this->enqueue(attempts: 1, lease: 'active');

        $mailer = self::createMock(MailerInterface::class);
        $mailer->expects(self::never())->method('send');

        self::assertFalse((new DeliverEmail($this->db, $mailer, codeAttempts: 2))->deliverNext());

        $row = $this->db->fetchAssociative(
            'SELECT status, attempts, payload, lease_expires_at, last_error FROM email_delivery WHERE id = ?',
            [$deliveryId],
        );
        self::assertSame('pending', $row['status']);
        self::assertSame(1, $row['attempts']);
        self::assertNotSame('{}', $row['payload']);
        self::assertNull($row['last_error']);
        self::assertSame(
            1,
            (int) $this->db->fetchOne(
                'SELECT count(*) FROM email_delivery WHERE id = ? AND lease_expires_at > CURRENT_TIMESTAMP',
                [$deliveryId],
            ),
        );
        self::assertSame(0, (int) $this->db->fetchOne("SELECT count(*) FROM email_delivery WHERE status = 'sent'"));
    }

    #[TestDox('Истёкший временный захват позволяет новому обработчику продолжить то же задание')]
    public function testExpiredLeaseLetsANewWorkerContinueTheSameSavedJob(): void
    {
        // The previous process stopped without finishing its attempt and the
        // lease has already run out; the job still points at its own attempt.
        $deliveryId = $this->enqueue(attempts: 1, lease: 'expired');
        self::assertSame(
            1,
            (int) $this->db->fetchOne(
                'SELECT count(*) FROM email_delivery WHERE id = ? AND lease_expires_at <= CURRENT_TIMESTAMP',
                [$deliveryId],
            ),
            'the stored attempt is finished by the restart path, not by a live worker',
        );

        $sent = [];
        $mailer = self::createMock(MailerInterface::class);
        $mailer->expects(self::once())->method('send')->willReturnCallback(
            static function (Email $email) use (&$sent): void {
                $sent[] = $email;
            },
        );

        // A new process builds its own worker and reads the same row again.
        self::assertTrue((new DeliverEmail($this->db, $mailer, codeAttempts: 2))->deliverNext());

        $row = $this->db->fetchAssociative(
            'SELECT status, attempts, payload, lease_expires_at, last_error FROM email_delivery WHERE id = ?',
            [$deliveryId],
        );
        self::assertSame('sent', $row['status']);
        self::assertSame(2, $row['attempts'], 'the restarted attempt continues the stored counter');
        self::assertSame('{}', $row['payload']);
        self::assertNull($row['lease_expires_at']);
        self::assertNull($row['last_error']);

        self::assertStringContainsString('2030-05-04 15:30', (string) $sent[0]->getTextBody());
        self::assertSame(self::RECIPIENT_EMAIL, $sent[0]->getTo()[0]->getAddress());

        // The restart reuses the saved business task instead of adding another one.
        self::assertSame(1, (int) $this->db->fetchOne('SELECT count(*) FROM email_delivery'));
        self::assertSame(
            1,
            (int) $this->db->fetchOne(
                'SELECT count(*) FROM email_delivery WHERE deduplication_key = ?',
                [self::DEDUPLICATION_KEY],
            ),
        );
    }

    #[TestDox('Исчерпание попыток после захвата завершает задание с диагностикой и без payload')]
    public function testExhaustedAttemptsAfterLeaseExpirationFailWithDiagnostics(): void
    {
        $deliveryId = $this->enqueue(attempts: 3, maxAttempts: 3, lease: 'expired');

        $mailer = self::createMock(MailerInterface::class);
        $mailer->expects(self::never())->method('send');

        $worker = new DeliverEmail($this->db, $mailer, codeAttempts: 2);
        self::assertTrue($worker->deliverNext(), 'the job is finished, not left pending');
        self::assertFalse($worker->deliverNext(), 'the bounded limit stops any further attempt');

        $row = $this->db->fetchAssociative(
            'SELECT status, attempts, max_attempts, payload, lease_expires_at, last_error FROM email_delivery WHERE id = ?',
            [$deliveryId],
        );
        self::assertSame('failed', $row['status']);
        self::assertSame(3, $row['attempts']);
        self::assertSame(3, $row['max_attempts']);
        self::assertSame('{}', $row['payload'], 'the stored snapshot is removed from the finished job');
        self::assertNull($row['lease_expires_at']);
        self::assertSame('Email delivery attempt limit reached after lease expiration.', $row['last_error']);
        self::assertSame(1, (int) $this->db->fetchOne('SELECT count(*) FROM email_delivery'));
    }

    /**
     * Store one `event_rescheduled` task exactly as the import leaves it.
     *
     * @param 'active'|'expired' $lease a live lease of a stopped worker, or an
     *                                 already expired lease
     */
    private function enqueue(string $lease, int $attempts, int $maxAttempts = 3): string
    {
        $leaseExpression = match ($lease) {
            'active' => "CURRENT_TIMESTAMP + INTERVAL '5 minutes'",
            'expired' => "CURRENT_TIMESTAMP - INTERVAL '1 second'",
        };

        return (string) $this->db->fetchOne(
            "INSERT INTO email_delivery (id, deduplication_key, recipient_email, template, payload, attempts, max_attempts, available_at, lease_expires_at)
             VALUES (gen_random_uuid(), :dedup, :recipient, 'event_rescheduled', :payload, :attempts, :maxAttempts, to_timestamp(0), {$leaseExpression})
             RETURNING id",
            [
                'dedup' => self::DEDUPLICATION_KEY,
                'recipient' => self::RECIPIENT_EMAIL,
                'payload' => json_encode([
                    'event_id' => 'event-42',
                    'reschedule_id' => self::RESCHEDULE_ID,
                    'event_title' => 'EventHub meetup',
                    'starts_at' => '2030-05-04T12:30:00+00:00',
                    'timezone' => 'Europe/Moscow',
                ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                'attempts' => $attempts,
                'maxAttempts' => $maxAttempts,
            ],
        );
    }
}
