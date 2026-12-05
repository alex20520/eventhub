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

            if (!in_array($row['template'], ['login_code', 'registration_confirmed', 'registration_group_summary', 'event_rescheduled', 'payment_refunded'], true)) {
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
            } elseif ('event_rescheduled' === $row['template']) {
                if (!$this->validReschedulePayload($payload)) {
                    $this->finishWithoutSending($id, $attempts, 'failed', 'Invalid event reschedule email payload.');

                    return [];
                }
            } elseif ('payment_refunded' === $row['template']) {
                if (!$this->validRefundPayload($payload)) {
                    $this->finishWithoutSending($id, $attempts, 'failed', 'Invalid refund email payload.');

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

    /**
     * The producer stores a snapshot of one accepted reschedule, so delivery
     * never rereads the current event: two quick reschedules keep their own
     * dates. Only the event title, the new absolute start and its IANA timezone
     * are required; a reschedule letter goes to one participant and does not
     * depend on the group or its composition.
     *
     * @param array<string, mixed> $payload
     */
    private function validReschedulePayload(array $payload): bool
    {
        foreach (['event_id', 'reschedule_id', 'event_title', 'starts_at', 'timezone'] as $field) {
            if (!isset($payload[$field]) || !is_string($payload[$field]) || '' === $payload[$field]) {
                return false;
            }
        }

        if (!$this->isUuid($payload['reschedule_id'])) {
            return false;
        }

        if (!in_array($payload['timezone'], \DateTimeZone::listIdentifiers(\DateTimeZone::ALL_WITH_BC), true)) {
            return false;
        }

        return null !== $this->absoluteMoment($payload['starts_at']);
    }

    /**
     * Сумма приходит готовой десятичной строкой из сохранённой операции возврата.
     *
     * @param array<string, mixed> $payload
     */
    private function validRefundPayload(array $payload): bool
    {
        foreach (['refund_id', 'event_id', 'event_title', 'starts_at', 'timezone', 'amount', 'currency'] as $field) {
            if (!isset($payload[$field]) || !is_string($payload[$field]) || '' === $payload[$field]) {
                return false;
            }
        }

        if (!$this->isUuid($payload['refund_id'])) {
            return false;
        }

        if (!in_array($payload['timezone'], \DateTimeZone::listIdentifiers(\DateTimeZone::ALL_WITH_BC), true)) {
            return false;
        }

        if (1 !== preg_match('/\A[0-9]+\.[0-9]{2}\z/', $payload['amount'])) {
            return false;
        }

        if (1 !== preg_match('/\A[A-Z]{3}\z/', $payload['currency'])) {
            return false;
        }

        return null !== $this->absoluteMoment($payload['starts_at']);
    }

    /**
     * Accept only an absolute instant written with its own offset (RFC 3339,
     * `Z` included). Relative PHP expressions and server-local strings are not
     * accepted, and the shape is checked before parsing: PHP's `P` also takes
     * words like `UTC` and out-of-range offsets such as `+99:99`, so it cannot
     * be trusted alone. An impossible calendar date is rejected as well.
     */
    private function absoluteMoment(string $value): ?\DateTimeImmutable
    {
        // Z or a numeric offset, valid field ranges, and 1–6 fraction digits.
        // `\z` rejects trailing null bytes and newlines.
        if (1 !== preg_match('/^\d{4}-(?:0[1-9]|1[0-2])-(?:0[1-9]|[12]\d|3[01])T(?:[01]\d|2[0-3]):[0-5]\d:[0-5]\d(?:\.\d{1,6})?(?:Z|[+-](?:[01]\d|2[0-3]):[0-5]\d)\z/', $value)) {
            return null;
        }

        foreach (['!Y-m-d\\TH:i:sP', '!Y-m-d\\TH:i:s.uP'] as $format) {
            try {
                $moment = \DateTimeImmutable::createFromFormat($format, $value);
            } catch (\ValueError) {
                return null;
            }

            if (false === $moment) {
                continue;
            }

            $errors = \DateTimeImmutable::getLastErrors();
            if (false !== $errors && (0 < $errors['warning_count'] || 0 < $errors['error_count'])) {
                return null;
            }

            return $moment;
        }

        return null;
    }

    /** @param array<string, mixed> $delivery */
    private function createMessage(array $delivery): Email
    {
        $payload = $delivery['payload'];
        if ('login_code' === $delivery['template']) {
            $subject = 'EventHub login code';
            $text = "Your EventHub login code is: {$payload['code']}\n\nThe code can be used only once.\n";
        } elseif ('event_rescheduled' === $delivery['template']) {
            $title = $payload['event_title'];
            $subject = 'Перенос мероприятия «'.preg_replace('/\s+/u', ' ', $title).'»';
            $when = $this->formatRussianEventMoment($payload['starts_at'], $payload['timezone']);
            $text = "Мероприятие «{$title}» перенесли.\nНовое начало — {$when}.\n"
                ."Часовой пояс мероприятия: {$payload['timezone']}.\n";
        } elseif ('payment_refunded' === $delivery['template']) {
            $when = $this->formatEventMoment($payload['starts_at'], $payload['timezone']);
            $subject = 'Оплата возвращена';
            $amount = $payload['amount'].' '.$payload['currency'];
            $text = "{$payload['event_title']}\n{$when}\n\n"
                ."К сожалению, мы не смогли восстановить ваши места после подтверждения оплаты.\n"
                ."Оплата возвращена: {$amount}.\n"
                ."Приносим извинения за доставленные неудобства.\n";
        } else {
            $when = $this->formatEventMoment($payload['starts_at'], $payload['timezone']);
            $summary = 'registration_group_summary' === $delivery['template'];
            $names = $summary ? implode(', ', $payload['participant_names']) : $payload['participant_name'];
            if (true === ($payload['payment_confirmed'] ?? false)) {
                $subject = $summary ? 'Оплата заявки подтверждена' : 'Ваше место подтверждено';
                $confirmation = $summary
                    ? "Оплата получена. Подтверждённые участники: {$names}."
                    : "{$names}, ваше место подтверждено. Оплата получена.";
                $text = "{$confirmation}\n\nМероприятие: {$payload['event_title']}\nНачало: {$when}\n";
            } else {
                $title = $payload['event_title'];
                $subjectTitle = preg_replace('/\s+/u', ' ', $title);
                $subject = ($summary ? 'Заявка подтверждена' : 'Вы записаны').' на «'.$subjectTitle.'»';
                $date = $this->formatRussianEventMoment($payload['starts_at'], $payload['timezone']);
                $text = $summary
                    ? "Ваша заявка на «{$title}» подтверждена.\nУчастники: {$names}.\n"
                    : "{$names}, вы записаны на «{$title}». Ваше место подтверждено.\n";
                $text .= "\nНачало — {$date}. Участие бесплатное.\n"
                    ."Детали записи доступны на сайте EventHub в разделе «Мои события».\n"
                    ."\nНомер заявки: {$payload['group_id']}\n";
                if (!$summary) {
                    $text .= "Номер записи: {$payload['registration_id']}\n";
                }
            }
        }

        return (new Email())
            ->from($this->senderEmail)
            ->to(new Address($delivery['recipient_email']))
            ->subject($subject)
            ->text($text);
    }

    private function formatRussianEventMoment(string $startsAt, string $timezone): string
    {
        $local = (new \DateTimeImmutable($startsAt))->setTimezone(new \DateTimeZone($timezone));
        $formatter = new \IntlDateFormatter('ru_RU', \IntlDateFormatter::NONE, \IntlDateFormatter::NONE, $timezone, null, "d MMMM y 'года в' HH:mm");

        return $formatter->format($local).' (UTC'.$local->format('P').')';
    }

    /** The stored moment is absolute, so the local text depends only on the snapshot IANA timezone. */
    private function formatEventMoment(string $startsAt, string $timezone): string
    {
        $local = (new \DateTimeImmutable($startsAt))->setTimezone(new \DateTimeZone($timezone));

        return $local->format('Y-m-d H:i T (P)').' '.$timezone;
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
