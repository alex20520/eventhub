<?php

declare(strict_types=1);

namespace App\Registration\Exception;

/** Отказы команды отмены в общем конверте ErrorResponse. */
final class CancellationRejected extends \RuntimeException
{
    /** @param array<string, mixed> $details */
    private function __construct(
        public readonly string $reason,
        string $message,
        public readonly array $details,
        public readonly int $statusCode,
    ) {
        parent::__construct($message);
    }

    public static function notFound(): self
    {
        return new self('registration_not_found', 'Запись не найдена.', [], 404);
    }

    public static function invalidRequest(): self
    {
        return new self(
            'invalid_cancellation_request',
            'Команда отмены не принимает тело запроса: исполнитель, сумма и время определяются сессией и серверными часами.',
            [],
            422,
        );
    }

    public static function closed(): self
    {
        return new self(
            'cancellation_closed',
            'Отмена закрыта: до начала мероприятия осталось меньше 15 минут.',
            [],
            409,
        );
    }

    public static function invalidKey(): self
    {
        return new self('invalid_cancellation_request', 'Idempotency-Key не должен превышать 200 символов.', [], 422);
    }

    public static function keyConflict(): self
    {
        return new self('idempotency_key_conflict', 'Этот ключ отмены уже использован для другого места.', [], 409);
    }

    /** @param 'expired'|'cancelled' $reason */
    public static function notCancellable(string $reason): self
    {
        return new self('registration_not_cancellable', 'Это место нельзя отменить.', ['reason' => $reason], 409);
    }
}
