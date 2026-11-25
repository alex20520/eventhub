<?php

declare(strict_types=1);

namespace App\Registration\Exception;

final class RegistrationRejected extends \RuntimeException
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

    public static function eventNotFound(): self
    {
        return new self('event_not_found', 'Мероприятие не найдено.', [], 404);
    }

    public static function registrationClosed(): self
    {
        return new self('registration_closed', 'Запись на мероприятие закрыта.', [], 409);
    }

    public static function registrationNotOpen(\DateTimeImmutable $opensAt): self
    {
        return new self(
            'registration_not_open',
            'Регистрация ещё не открыта.',
            ['registration_opens_at' => $opensAt->format(\DateTimeInterface::ATOM)],
            409,
        );
    }

    public static function capacityConflict(): self
    {
        return new self(
            'capacity_conflict',
            'Объявленная вместимость меньше уже занятых мест — регистрация закрыта до исправления источника.',
            [],
            409,
        );
    }

    public static function noSeats(int $available): self
    {
        return new self('no_seats', 'Свободных мест не осталось.', ['available' => $available], 409);
    }

    /** @param list<string> $emails */
    public static function alreadyRegistered(array $emails): self
    {
        return new self('already_registered', 'Эти адреса уже занимают место на мероприятии.', ['emails' => $emails], 409);
    }

    /** @param list<string> $emails */
    public static function duplicateParticipant(array $emails): self
    {
        return new self('duplicate_participant', 'Один и тот же адрес указан в заявке несколько раз.', ['emails' => $emails], 422);
    }

    public static function representativeLimitExceeded(int $limit, int $remaining): self
    {
        return new self(
            'representative_limit_exceeded',
            'Превышен лимит представителей: не более пяти мест на одно мероприятие.',
            ['limit' => $limit, 'remaining' => $remaining],
            409,
        );
    }

    public static function idempotencyConflict(): self
    {
        return new self(
            'idempotency_key_conflict',
            'Ключ повторного использования уже применён к другому запросу.',
            [],
            409,
        );
    }

    public static function malformedBody(string $reason): self
    {
        return new self('invalid_registration_request', $reason, [], 422);
    }

    public static function rateLimited(int $retryAfter): self
    {
        return new self('rate_limited', 'Слишком частые заявки, повторите позже.', ['retry_after' => $retryAfter], 429);
    }
}
