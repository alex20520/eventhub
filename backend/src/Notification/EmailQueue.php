<?php

declare(strict_types=1);

namespace App\Notification;

use Doctrine\DBAL\Connection;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/** Use the business operation's connection and transaction so a rollback also removes its emails. */
final readonly class EmailQueue
{
    public function __construct(
        private Connection $connection,
        #[Autowire('%env(int:DELIVERY_ATTEMPTS)%')] private int $deliveryAttempts,
    ) {
    }

    /** @param array<string, mixed> $payload */
    public function enqueue(
        string $deduplicationKey,
        string $recipientEmail,
        string $template,
        array $payload,
        ?\DateTimeImmutable $expiresAt = null,
    ): void {
        $this->connection->executeStatement(
            'INSERT INTO email_delivery (id, deduplication_key, recipient_email, template, payload, max_attempts, expires_at)
             VALUES (gen_random_uuid(), ?, ?, ?, ?, ?, ?)',
            [
                $deduplicationKey,
                $recipientEmail,
                $template,
                json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                $this->deliveryAttempts,
                $expiresAt?->format('Y-m-d H:i:s.uP'),
            ],
        );
    }
}
