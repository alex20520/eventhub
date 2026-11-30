<?php

declare(strict_types=1);

namespace App\Payment;

/**
 * Итог прохода выбора предложения оплаты под блокировкой мероприятия.
 */
final readonly class PaymentOfferDecision
{
    /**
     * @param list<string> $unresolvedAttemptIds прежние попытки, которые нужно сверить перед заменой
     * @param ?string      $frontier             отпечаток набора попыток, снятый до сверки
     */
    private function __construct(
        public ?PreparedPaymentAttempt $attempt,
        public ?string $waitingAttemptId,
        public array $unresolvedAttemptIds,
        public ?string $frontier,
    ) {
    }

    public static function attempt(PreparedPaymentAttempt $attempt): self
    {
        return new self($attempt, null, [], null);
    }

    /** Показывать сохранённый факт без ссылки: предлагать сейчас нельзя. */
    public static function waiting(string $attemptId): self
    {
        return new self(null, $attemptId, [], null);
    }

    /** @param list<string> $unresolvedAttemptIds */
    public static function replacement(array $unresolvedAttemptIds, string $frontier): self
    {
        return new self(null, null, $unresolvedAttemptIds, $frontier);
    }
}
