<?php

declare(strict_types=1);

namespace App\Notification;

use Doctrine\DBAL\Connection;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\Email;

final readonly class DeliverEmail
{
    public function __construct(
        private Connection $connection,
        private MailerInterface $mailer,
        #[Autowire('%env(int:CODE_ATTEMPTS)%')] private int $codeAttempts,
        private int $leaseSeconds = 60,
        private int $retryDelaySeconds = 60,
        private string $senderEmail = 'no-reply@eventhub.local',
    ) {
        if ($leaseSeconds <= 0) {
            throw new \InvalidArgumentException('The delivery lease must be positive.');
        }

        if ($retryDelaySeconds < 0) {
            throw new \InvalidArgumentException('The retry delay cannot be negative.');
        }
    }

    public function deliverNext(): bool
    {
        $delivery = $this->claimNext();

        if (null === $delivery) {
            return false;
        }

        if ([] === $delivery) {
            return true;
        }

        try {
            $this->mailer->send($this->createMessage($delivery['recipient_email'], $delivery['code']));
        } catch (\Throwable $exception) {
            $this->markAttemptFailed($delivery, $exception::class);

            return true;
        }

        $this->markSent($delivery['id'], $delivery['attempt']);

        return true;
    }

    /**
     * @return array{id: string, attempt: int, max_attempts: int, recipient_email: string, code: string}|array{}|null
     */
    private function claimNext(): ?array
    {
        return $this->connection->transactional(function (): ?array {
            $row = $this->connection->fetchAssociative(
                "SELECT id, recipient_email, template, payload, attempts, max_attempts,
                    CASE WHEN expires_at IS NOT NULL AND expires_at <= CURRENT_TIMESTAMP THEN 1 ELSE 0 END AS expired
                 FROM email_delivery
                 WHERE status = 'pending'
                    AND available_at <= CURRENT_TIMESTAMP
                    AND (lease_expires_at IS NULL OR lease_expires_at <= CURRENT_TIMESTAMP)
                 ORDER BY available_at, created_at, id
                 LIMIT 1
                 FOR UPDATE SKIP LOCKED",
            );

            if (false === $row) {
                return null;
            }

            $id = (string) $row['id'];
            $attempts = (int) $row['attempts'];
            $maxAttempts = (int) $row['max_attempts'];

            if (1 === (int) $row['expired']) {
                $this->finishWithoutSending($id, $attempts, 'skipped', 'Delivery expired before sending.');

                return [];
            }

            if ('login_code' !== $row['template']) {
                $this->finishWithoutSending($id, $attempts, 'failed', 'Unsupported email template.');

                return [];
            }

            $payload = $this->decodePayload((string) $row['payload']);
            $verificationId = $payload['verification_id'] ?? null;
            $code = $payload['code'] ?? null;

            if (!is_string($verificationId) || !$this->isUuid($verificationId) || !is_string($code) || '' === $code) {
                $this->finishWithoutSending($id, $attempts, 'failed', 'Invalid login code payload.');

                return [];
            }

            $isCurrent = $this->connection->fetchOne(
                'SELECT 1 FROM email_verification_request
                 WHERE id = ?
                    AND consumed_at IS NULL
                    AND replaced_at IS NULL
                    AND expires_at > CURRENT_TIMESTAMP
                    AND attempts < ?',
                [$verificationId, $this->codeAttempts],
            );

            if (1 !== (int) $isCurrent) {
                $this->finishWithoutSending($id, $attempts, 'skipped', 'Login code is expired, replaced, already used, or has reached its attempt limit.');

                return [];
            }

            if ($attempts >= $maxAttempts) {
                $this->finishWithoutSending($id, $attempts, 'failed', 'Email delivery attempt limit reached after lease expiration.');

                return [];
            }

            $attempt = $attempts + 1;
            $this->connection->executeStatement(
                "UPDATE email_delivery
                 SET attempts = ?, lease_expires_at = CURRENT_TIMESTAMP + (? * INTERVAL '1 second'), updated_at = CURRENT_TIMESTAMP
                 WHERE id = ? AND status = 'pending'",
                [$attempt, $this->leaseSeconds, $id],
            );

            return [
                'id' => $id,
                'attempt' => $attempt,
                'max_attempts' => $maxAttempts,
                'recipient_email' => (string) $row['recipient_email'],
                'code' => $code,
            ];
        });
    }

    /** @return array<string, mixed> */
    private function decodePayload(string $json): array
    {
        try {
            $payload = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return [];
        }

        return is_array($payload) ? $payload : [];
    }

    private function isUuid(string $value): bool
    {
        return 1 === preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $value);
    }

    private function createMessage(string $recipientEmail, string $code): Email
    {
        return (new Email())
            ->from($this->senderEmail)
            ->to($recipientEmail)
            ->subject('EventHub login code')
            ->text("Your EventHub login code is: {$code}\n\nThe code can be used only once.\n");
    }

    private function markSent(string $id, int $attempt): void
    {
        $this->connection->executeStatement(
            "UPDATE email_delivery
             SET status = 'sent', payload = '{}'::json, lease_expires_at = NULL, last_error = NULL,
                 sent_at = CURRENT_TIMESTAMP, updated_at = CURRENT_TIMESTAMP
             WHERE id = ? AND attempts = ? AND status = 'pending'",
            [$id, $attempt],
        );
    }

    /** @param array{id: string, attempt: int, max_attempts: int, recipient_email: string, code: string} $delivery */
    private function markAttemptFailed(array $delivery, string $errorType): void
    {
        if ($delivery['attempt'] >= $delivery['max_attempts']) {
            $this->connection->executeStatement(
                "UPDATE email_delivery
                 SET status = 'failed', payload = '{}'::json, lease_expires_at = NULL, last_error = ?, updated_at = CURRENT_TIMESTAMP
                 WHERE id = ? AND attempts = ? AND status = 'pending'",
                [$errorType, $delivery['id'], $delivery['attempt']],
            );

            return;
        }

        $this->connection->executeStatement(
            "UPDATE email_delivery
             SET status = 'pending', available_at = CURRENT_TIMESTAMP + (? * INTERVAL '1 second'),
                 lease_expires_at = NULL, last_error = ?, updated_at = CURRENT_TIMESTAMP
             WHERE id = ? AND attempts = ? AND status = 'pending'",
            [$this->retryDelaySeconds, $errorType, $delivery['id'], $delivery['attempt']],
        );
    }

    private function finishWithoutSending(string $id, int $attempt, string $status, string $error): void
    {
        $this->connection->executeStatement(
            "UPDATE email_delivery
             SET status = ?, payload = '{}'::json, lease_expires_at = NULL, last_error = ?, updated_at = CURRENT_TIMESTAMP
             WHERE id = ? AND attempts = ? AND status = 'pending'",
            [$status, $error, $id, $attempt],
        );
    }
}
