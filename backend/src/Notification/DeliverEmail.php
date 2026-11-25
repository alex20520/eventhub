<?php

declare(strict_types=1);

namespace App\Notification;

use Doctrine\DBAL\Connection;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\Address;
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
            $this->mailer->send($this->createMessage($delivery));
        } catch (\Throwable $exception) {
            $this->markAttemptFailed($delivery, $exception::class);

            return true;
        }

        $this->markSent($delivery['id'], $delivery['attempt']);

        return true;
    }

    /**
     * @return array<string, mixed>|array{}|null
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

            if (!in_array($row['template'], ['login_code', 'registration_confirmed', 'registration_group_summary'], true)) {
                $this->finishWithoutSending($id, $attempts, 'failed', 'Unsupported email template.');

                return [];
            }

            $payload = $this->decodePayload((string) $row['payload']);
            if ('login_code' === $row['template']) {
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
            } elseif (!$this->validRegistrationPayload($row['template'], $payload)) {
                $this->finishWithoutSending($id, $attempts, 'failed', 'Invalid registration email payload.');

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
                'template' => (string) $row['template'],
                'payload' => $payload,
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

    /** @param array<string, mixed> $payload */
    private function validRegistrationPayload(string $template, array $payload): bool
    {
        foreach (['group_id', 'event_id', 'event_title', 'starts_at', 'timezone'] as $field) {
            if (!isset($payload[$field]) || !is_string($payload[$field]) || '' === $payload[$field]) {
                return false;
            }
        }
        if (!in_array($payload['timezone'], \DateTimeZone::listIdentifiers(\DateTimeZone::ALL_WITH_BC), true)) {
            return false;
        }
        try {
            new \DateTimeImmutable($payload['starts_at']);
        } catch (\Exception) {
            return false;
        }
        if ('registration_confirmed' === $template) {
            return isset($payload['registration_id'], $payload['participant_name']) && is_string($payload['registration_id']) && is_string($payload['participant_name']);
        }

        return isset($payload['participant_names']) && is_array($payload['participant_names']) && [] !== $payload['participant_names']
            && count(array_filter($payload['participant_names'], is_string(...))) === count($payload['participant_names']);
    }

    /** @param array<string, mixed> $delivery */
    private function createMessage(array $delivery): Email
    {
        $payload = $delivery['payload'];
        if ('login_code' === $delivery['template']) {
            $subject = 'EventHub login code';
            $text = "Your EventHub login code is: {$payload['code']}\n\nThe code can be used only once.\n";
        } else {
            $local = (new \DateTimeImmutable($payload['starts_at']))->setTimezone(new \DateTimeZone($payload['timezone']));
            $when = $local->format('Y-m-d H:i T (P)').' '.$payload['timezone'];
            $summary = 'registration_group_summary' === $delivery['template'];
            $subject = $summary ? 'EventHub group confirmation' : 'EventHub registration confirmed';
            $names = $summary ? implode(', ', $payload['participant_names']) : $payload['participant_name'];
            $text = "{$payload['event_title']}\n{$when}\n{$names}\nGroup: {$payload['group_id']}\n";
            if (!$summary) {
                $text .= "Registration: {$payload['registration_id']}\n";
            }
        }

        return (new Email())
            ->from($this->senderEmail)
            ->to(new Address($delivery['recipient_email']))
            ->subject($subject)
            ->text($text);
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

    /** @param array<string, mixed> $delivery */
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
             SET status = 'pending',
                 available_at = CASE WHEN ? = 0 THEN available_at ELSE CURRENT_TIMESTAMP + (? * INTERVAL '1 second') END,
                 lease_expires_at = NULL, last_error = ?, updated_at = CURRENT_TIMESTAMP
             WHERE id = ? AND attempts = ? AND status = 'pending'",
            [$this->retryDelaySeconds, $this->retryDelaySeconds, $errorType, $delivery['id'], $delivery['attempt']],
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
