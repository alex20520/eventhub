<?php

declare(strict_types=1);

namespace App\Tests\Notification;

use App\Notification\DeliverEmail;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Mailer\MailerInterface;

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
}
