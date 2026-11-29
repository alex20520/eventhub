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

    /**
     * The unique deduplication key is the business identity of the task, so
     * enqueueing the same task again is a no-op instead of an error: a repeated
     * import, a retried use case or a batch that is replayed after a failure
     * keeps the single saved task instead of breaking the caller's transaction.
     *
     * @param array<string, mixed> $payload
     */
    public function enqueue(
        string $deduplicationKey,
        string $recipientEmail,
        string $template,
        array $payload,
        ?\DateTimeImmutable $expiresAt = null,
    ): void {
        $this->connection->executeStatement(
            'INSERT INTO email_delivery (id, deduplication_key, recipient_email, template, payload, max_attempts, expires_at)
             VALUES (gen_random_uuid(), ?, ?, ?, ?, ?, ?)
             ON CONFLICT (deduplication_key) DO NOTHING',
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
