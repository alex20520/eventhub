<?php

declare(strict_types=1);

namespace App\Payment;

/**
 * Exact conversion between integer minor units and the decimal string the
 * payment gateway requires. No float arithmetic is involved, so a stored
 * int64 amount is transported without rounding.
 */
final class Money
{
    public const string DEFAULT_CURRENCY = 'RUB';

    public static function decimal(int $amountMinor): string
    {
        if ($amountMinor < 0) {
            throw new \InvalidArgumentException('A gateway amount cannot be negative.');
        }

        return intdiv($amountMinor, 100).'.'.str_pad((string) ($amountMinor % 100), 2, '0', STR_PAD_LEFT);
    }

    /** JSON keeps a SmallInteger as a number and a bigger exact value as a string. */
    public static function wire(int $amountMinor): int|string
    {
        return $amountMinor <= 9007199254740991 ? $amountMinor : (string) $amountMinor;
    }

    /**
     * The same wire form for a stored numeric amount read back as digits.
     *
     * A sum is numeric in PostgreSQL, so it can be read exactly as a decimal
     * string instead of passing through a float or overflowing an integer. A
     * value beyond the supported integer range stays an exact decimal string.
     */
    public static function wireNumeric(string $amountMinor): int|string
    {
        if (1 !== preg_match('/\A[0-9]+\z/', $amountMinor)) {
            throw new \InvalidArgumentException('A stored minor amount is a non-negative decimal integer.');
        }
        if (strlen($amountMinor) > 19 || (19 === strlen($amountMinor) && strcmp($amountMinor, (string) PHP_INT_MAX) > 0)) {
            return $amountMinor;
        }

        return self::wire((int) $amountMinor);
    }
}
