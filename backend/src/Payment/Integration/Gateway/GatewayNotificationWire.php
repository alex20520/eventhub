<?php

declare(strict_types=1);

namespace App\Payment\Integration\Gateway;

/**
 * The wire vocabulary of a signed gateway notification.
 *
 * The double signs the exact JSON bytes it sends with HMAC-SHA256 and repeats
 * the notification id in a header. Everything that reads a notification uses
 * these names, so the signature check, the binding constraints and the inbox
 * agree on one set of header names, patterns and accepted values.
 */
final class GatewayNotificationWire
{
    /** The gateway posts only this document type. */
    public const string TYPE = 'notification';

    /** The signature header: `sha256=` plus the lowercase hex HMAC. */
    public const string SIGNATURE_HEADER = 'X-Gateway-Signature';

    /** The notification id header; it must repeat the body `id`. */
    public const string EVENT_ID_HEADER = 'X-Gateway-Event-Id';

    /** Shape of the signature header value. */
    public const string SIGNATURE_PATTERN = '/\Asha256=[0-9a-f]{64}\z/';

    /** A bounded printable identifier: gateway event, payment and refund ids. */
    public const string ID_PATTERN = '/\A[\x21-\x7E]{1,64}\z/';

    /** Statuses the gateway reports inside an object; a refusal is `canceled`. */
    public const array OBJECT_STATUSES = ['succeeded', 'canceled'];

    private function __construct()
    {
    }
}
