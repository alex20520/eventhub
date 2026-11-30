<?php

declare(strict_types=1);

namespace App\Payment;

/**
 * A deliberate refusal of a payment request (command or status read). The HTTP
 * listener turns it into the shared ErrorResponse envelope; no gateway or seat
 * state is faked here.
 */
final class PaymentRejected extends \RuntimeException
{
    /**
     * @param array<string, mixed> $details
     */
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
        return new self('registration_group_not_found', 'Группа заявок не найдена.', [], 404);
    }

    public static function invalidRequest(string $message = 'Укажите целочисленную версию состава paymentVersion.'): self
    {
        return new self('invalid_payment_request', $message, [], 422);
    }

    public static function versionConflict(int $requested, int $current): self
    {
        return new self(
            'payment_version_conflict',
            'Состав заявки изменился. Прочитайте актуальную версию и повторите оплату.',
            ['requestedVersion' => $requested, 'currentVersion' => $current],
            409,
        );
    }

    public static function notAvailable(string $reason): self
    {
        return new self('payment_not_available', 'Оплата этой заявки сейчас недоступна.', ['reason' => $reason], 409);
    }

    public static function alreadyAccounted(): self
    {
        return new self('payment_already_accounted', 'Оплата заявки уже учтена.', [], 409);
    }

    public static function idempotencyConflict(): self
    {
        return new self('idempotency_key_conflict', 'Ключ повтора уже использован для другой операции.', [], 409);
    }
}
