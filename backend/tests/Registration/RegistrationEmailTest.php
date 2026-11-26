<?php

declare(strict_types=1);

namespace App\Tests\Registration;

use App\Notification\DeliverEmail;
use App\Registration\CreateRegistration;
use App\Registration\SeatParticipant;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\Email;

#[TestDox('Письма о регистрации и восстановление доставки после сбоев')]
final class RegistrationEmailTest extends KernelTestCase
{
    use RegistrationFixtures;

    private string $eventId;
    private string $author;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->db = self::getContainer()->get(Connection::class);
        $this->db->beginTransaction();
        // Isolate claims from previously queued test messages, rolling back at teardown.
        $this->db->executeStatement('DELETE FROM email_delivery');
        $this->eventId = 'email-'.bin2hex(random_bytes(5));
        $this->author = $this->seedUser('email-author@example.org');
        $this->seedEvent($this->eventId, ['startsAt' => '2030-05-04T12:30:00Z', 'timezone' => 'Asia/Vladivostok']);
    }

    protected function tearDown(): void
    {
        $this->db->rollBack();
        parent::tearDown();
    }

    #[TestDox('Письма сохраняют часовой пояс события, а повтор регистрации не создаёт повторных доставок')]
    public function testTemplatesKeepEventTimezoneAndReplayDoesNotEnqueueAgain(): void
    {
        $create = self::getContainer()->get(CreateRegistration::class);
        $participants = [new SeatParticipant('Alice', 'alice@example.org'), new SeatParticipant('Bob', 'bob@example.org')];
        $create->create($this->author, 'email-author@example.org', $this->eventId, $participants, 'email-key');
        $this->db->executeStatement('UPDATE email_delivery SET available_at = to_timestamp(0)');
        $create->create($this->author, 'email-author@example.org', $this->eventId, $participants, 'email-key');
        self::assertSame(3, (int) $this->db->fetchOne('SELECT count(*) FROM email_delivery'));
        $messages = [];
        $mailer = self::createMock(MailerInterface::class);
        $mailer->expects(self::exactly(3))->method('send')->willReturnCallback(static function (Email $message) use (&$messages): void {
            $messages[] = $message;
        });
        $worker = new DeliverEmail($this->db, $mailer, 5);
        foreach (range(1, 3) as $_) {
            self::assertTrue($worker->deliverNext());
        }
        self::assertFalse($worker->deliverNext());
        $recipients = [];
        foreach ($messages as $message) {
            $recipients[] = $message->getTo()[0]->getAddress();
            self::assertStringContainsString('2030-05-04 22:30', $message->getTextBody());
            self::assertStringContainsString('Asia/Vladivostok', $message->getTextBody());
            self::assertStringContainsString('+10:00', $message->getTextBody());
        }
        self::assertEqualsCanonicalizing(['alice@example.org', 'bob@example.org', 'email-author@example.org'], $recipients);
        self::assertSame(3, (int) $this->db->fetchOne("SELECT count(*) FROM email_delivery WHERE status = 'sent' AND payload::text = '{}'"));
        self::assertSame(2, $this->countSeats($this->eventId, 'confirmed'));
    }

    #[TestDox('Аренда задания, сбой SMTP и исчерпание повторов доставки не отменяют подтверждённые места')]
    public function testSmtpFailureRestartLeaseAndRetryLimitDoNotCancelSeats(): void
    {
        self::getContainer()->get(CreateRegistration::class)->create(
            $this->author, 'email-author@example.org', $this->eventId, [new SeatParticipant('Alice', 'alice@example.org')], null,
        );
        $this->db->executeStatement("UPDATE email_delivery SET available_at = to_timestamp(0), max_attempts = 2, lease_expires_at = clock_timestamp() + interval '1 minute'");
        $failingMailer = self::createMock(MailerInterface::class);
        $failingMailer->expects(self::exactly(2))->method('send')->willThrowException(new \RuntimeException('SMTP unavailable'));
        $worker = new DeliverEmail($this->db, $failingMailer, 5, retryDelaySeconds: 0);
        self::assertFalse($worker->deliverNext(), 'An active lease cannot be reclaimed.');
        $id = $this->db->fetchOne('SELECT id FROM email_delivery ORDER BY id LIMIT 1');
        $this->db->executeStatement('UPDATE email_delivery SET lease_expires_at = NULL WHERE id = ?', [$id]);
        self::assertTrue($worker->deliverNext());
        $row = $this->db->fetchAssociative('SELECT status, attempts, payload, lease_expires_at FROM email_delivery WHERE id = ?', [$id]);
        self::assertSame('pending', $row['status']);
        self::assertSame(1, $row['attempts']);
        self::assertNotSame('{}', $row['payload']);
        self::assertNull($row['lease_expires_at']);
        $restarted = new DeliverEmail($this->db, $failingMailer, 5, retryDelaySeconds: 0);
        self::assertTrue($restarted->deliverNext());
        self::assertSame('failed', $this->db->fetchOne('SELECT status FROM email_delivery WHERE id = ?', [$id]));
        self::assertSame('{}', $this->db->fetchOne('SELECT payload FROM email_delivery WHERE id = ?', [$id]));
        self::assertSame(1, $this->countSeats($this->eventId, 'confirmed'));
    }
}
