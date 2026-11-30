<?php

declare(strict_types=1);

namespace App\Payment;

/**
 * A signed notification the durable inbox refuses to accept.
 *
 * The reason is a stable code of the shared error envelope, and `details.reason`
 * names the concrete contradiction. Both are safe operational diagnostics: they
 * never contain the signature, the raw body, the signed document as a whole or
 * participant data. Nothing is written before every check passes, so a refusal
 * leaves payments, seats and accepted notifications untouched.
 */
final class GatewayNotificationRejected extends \RuntimeException
{
    /** The delivery is not signed with the configured gateway secret. */
    public const string INVALID_SIGNATURE = 'invalid_gateway_signature';

    /** The document is well-formed for nobody, whatever the signature says. */
    public const string INVALID_DOCUMENT = 'invalid_payment_notification';

    /** The signed document contradicts stored or previously accepted facts. */
    public const string CONFLICT = 'payment_notification_conflict';

    /** `details.reason` values of a conflict. */
    public const string EVENT_ID_MISMATCH = 'event_id_mismatch';
    public const string EVENT_BODY_CONFLICT = 'event_body_conflict';
    public const string ATTEMPT_METADATA_MISMATCH = 'attempt_metadata_mismatch';
    public const string EVENT_STATUS_MISMATCH = 'event_status_mismatch';
    public const string AMOUNT_MISMATCH = 'amount_mismatch';
    public const string CURRENCY_MISMATCH = 'currency_mismatch';
    public const string GATEWAY_PAYMENT_MISMATCH = 'gateway_payment_mismatch';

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

    public static function invalidSignature(): self
    {
        return new self(self::INVALID_SIGNATURE, 'Подпись уведомления отсутствует или неверна.', [], 401);
    }

    public static function invalidDocument(): self
    {
        return new self(self::INVALID_DOCUMENT, 'Уведомление шлюза не соответствует контракту.', [], 422);
    }

    public static function conflict(string $detail): self
    {
        return new self(
            self::CONFLICT,
            'Уведомление шлюза противоречит сохранённым данным.',
            ['reason' => $detail],
            409,
        );
    }
}
