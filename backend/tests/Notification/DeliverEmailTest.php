<?php

declare(strict_types=1);

namespace App\Tests\Notification;

use App\Notification\DeliverEmail;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\Email;

#[TestDox('Доставка писем из очереди')]
final class DeliverEmailTest extends KernelTestCase
{
    #[\PHPUnit\Framework\Attributes\TestDox('Пропускает доставку при исчерпании попыток кода')]
    public function testSkipsDeliveryWhenCodeAttemptsExhausted(): void
    {
        self::bootKernel();
        $db = self::getContainer()->get(Connection::class);

        $db->beginTransaction();

        try {
            $verificationId = $db->fetchOne(
                "INSERT INTO email_verification_request (id, normalized_email, code_hash, expires_at, attempts)
                 VALUES (gen_random_uuid(), :email, :hash, NOW() + INTERVAL '1 hour', :attempts)
                 RETURNING id",
                ['email' => 'user@example.com', 'hash' => sha1('123456'), 'attempts' => 2],
            );

            $deliveryId = $db->fetchOne(
                "INSERT INTO email_delivery (id, deduplication_key, recipient_email, template, payload, attempts, max_attempts, available_at)
                 VALUES (gen_random_uuid(), :dedup, :recipient, 'login_code', :payload, 0, 3, to_timestamp(0))
                 RETURNING id",
                [
                    'dedup' => 'login:'.$verificationId,
                    'recipient' => 'user@example.com',
                    'payload' => json_encode(['verification_id' => $verificationId, 'code' => '123456']),
                ],
            );

            $mailer = $this->createMock(MailerInterface::class);
            $mailer->expects(self::never())->method('send');

            $deliverEmail = new DeliverEmail($db, $mailer, codeAttempts: 2);
            $deliverEmail->deliverNext();

            $row = $db->fetchAssociative(
                'SELECT status, payload FROM email_delivery WHERE id = :id',
                ['id' => $deliveryId],
            );

            self::assertSame('skipped', $row['status']);
            self::assertSame('{}', $row['payload']);
        } finally {
            $db->rollBack();
        }
    }

    #[\PHPUnit\Framework\Attributes\TestDox('Отправляет подтверждение регистрации ровно одному сохранённому получателю')]
    #[\PHPUnit\Framework\Attributes\DataProvider('recipientEmailProvider')]
    public function testRegistrationConfirmationUsesStoredRecipient(string $recipientEmail): void
    {
        self::bootKernel();
        $db = self::getContainer()->get(Connection::class);

        $db->beginTransaction();

        try {
            $db->executeStatement('DELETE FROM email_delivery');
            $db->executeStatement(
                "INSERT INTO email_delivery (id, deduplication_key, recipient_email, template, payload, attempts, max_attempts, available_at)
                 VALUES (gen_random_uuid(), :dedup, :recipient, 'registration_confirmed', :payload, 0, 3, to_timestamp(0))",
                [
                    'dedup' => 'registration-confirmed:'.$recipientEmail,
                    'recipient' => $recipientEmail,
                    'payload' => json_encode([
                        'registration_id' => 'b01d5472-e722-48f2-a9ea-958d713dd3e8',
                        'participant_name' => 'Alice',
                        'group_id' => 'f71c54c5-e9a4-4f34-b67f-e63b6de04312',
                        'event_id' => '2bc0f58d-e28d-4308-a57a-21ed26a49f24',
                        'event_title' => 'EventHub meetup',
                        'starts_at' => '2030-05-04T12:30:00Z',
                        'timezone' => 'Asia/Vladivostok',
                    ], JSON_THROW_ON_ERROR),
                ],
            );

            $capturedEmail = null;
            $mailer = $this->createMock(MailerInterface::class);
            $mailer->expects(self::once())->method('send')->willReturnCallback(
                static function (Email $email) use (&$capturedEmail): void {
                    $capturedEmail = $email;
                },
            );

            $deliverEmail = new DeliverEmail($db, $mailer, codeAttempts: 2);

            self::assertTrue($deliverEmail->deliverNext());
            self::assertInstanceOf(Email::class, $capturedEmail);
            self::assertCount(1, $capturedEmail->getTo());
            self::assertSame($recipientEmail, $capturedEmail->getTo()[0]->getAddress());
        } finally {
            $db->rollBack();
        }
    }

    public static function recipientEmailProvider(): iterable
    {
        yield 'обычный адрес' => ['user@example.org'];
        yield 'адрес с quoted local-part' => ['"a<other@example.org>"@example.org'];
    }
}
