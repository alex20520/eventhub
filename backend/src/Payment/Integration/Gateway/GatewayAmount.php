<?php

declare(strict_types=1);

namespace App\Payment\Integration\Gateway;

/**
 * The exact decimal money string of the gateway wire format.
 *
 * The same pattern is both the validator constraint of a gateway document and
 * the parser that turns the value into integer minor units, so a creation
 * answer and a signed notification accept exactly the same strings. No float
 * arithmetic is involved, so a stored int64 amount is transported without
 * rounding.
 */
final class GatewayAmount
{
    /** One exact decimal string: up to 17 integer digits and up to 2 decimals. */
    public const string PATTERN = '/\A([0-9]{1,17})(?:\.([0-9]{1,2}))?\z/';

    /** The gateway currency is a three-letter uppercase code. */
    public const string CURRENCY_PATTERN = '/\A[A-Z]{3}\z/';

    private function __construct()
    {
    }

    /**
     * @throws GatewayProtocolViolation when the value is not exactly representable
     */
    public static function minor(string $value): int
    {
        if (1 !== preg_match(self::PATTERN, $value, $matches)) {
            throw new GatewayProtocolViolation('The gateway amount is not an exact decimal string.');
        }
        $digits = str_pad($matches[2] ?? '', 2, '0', STR_PAD_RIGHT);
        $minor = ltrim($matches[1].$digits, '0');
        $minor = '' === $minor ? '0' : $minor;
        if (strlen($minor) > 19 || (19 === strlen($minor) && strcmp($minor, (string) PHP_INT_MAX) > 0)) {
            throw new GatewayProtocolViolation('The gateway amount is outside the supported integer range.');
        }

        return (int) $minor;
    }
}
