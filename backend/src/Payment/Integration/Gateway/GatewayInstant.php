<?php

declare(strict_types=1);

namespace App\Payment\Integration\Gateway;

/**
 * The exact absolute instant of the gateway wire format.
 *
 * The same pattern is both the validator constraint of a gateway document and
 * the parser, so a creation answer and a signed notification accept exactly the
 * same instants. Relative strings, normalized invalid dates and NUL are
 * rejected before they can reach storage, and the fractional second precision
 * is kept as sent.
 */
final class GatewayInstant
{
    /**
     * An absolute RFC3339 instant with a real calendar date, an explicit offset
     * and zero to six fractional digits.
     */
    public const string PATTERN = '/\A([0-9]{4})-([0-9]{2})-([0-9]{2})[Tt]([0-9]{2}):([0-9]{2}):([0-9]{2})(?:\.([0-9]{1,6}))?([Zz]|[+-][0-9]{2}:[0-9]{2})\z/';

    private function __construct()
    {
    }

    /**
     * @throws GatewayProtocolViolation when the value is not an exact absolute instant
     */
    public static function parse(string $value): \DateTimeImmutable
    {
        if (1 !== preg_match(self::PATTERN, $value, $matches)) {
            throw new GatewayProtocolViolation('The gateway capture time is not an absolute RFC3339 instant.');
        }
        $year = (int) $matches[1];
        $month = (int) $matches[2];
        $day = (int) $matches[3];
        if (!checkdate($month, $day, $year)
            || (int) $matches[4] > 23
            || (int) $matches[5] > 59
            || (int) $matches[6] > 59
        ) {
            throw new GatewayProtocolViolation('The gateway capture time has no valid calendar date or time.');
        }
        $offset = strtoupper($matches[8]);
        if ('Z' !== $offset) {
            [$offsetHours, $offsetMinutes] = array_map('intval', explode(':', substr($offset, 1)));
            if ($offsetHours > 23 || $offsetMinutes > 59) {
                throw new GatewayProtocolViolation('The gateway capture time has an invalid offset.');
            }
        }
        $fraction = str_pad($matches[7] ?? '', 6, '0', STR_PAD_RIGHT);
        $canonical = sprintf(
            '%04d-%02d-%02dT%02d:%02d:%02d.%s%s',
            $year,
            $month,
            $day,
            (int) $matches[4],
            (int) $matches[5],
            (int) $matches[6],
            $fraction,
            'Z' === $offset ? '+00:00' : $matches[8],
        );
        $parsed = \DateTimeImmutable::createFromFormat('Y-m-d\TH:i:s.uP', $canonical);
        $errors = \DateTimeImmutable::getLastErrors();
        if (false === $parsed || (is_array($errors) && (0 < $errors['warning_count'] || 0 < $errors['error_count']))) {
            throw new GatewayProtocolViolation('The gateway capture time could not be parsed exactly.');
        }

        return $parsed;
    }
}
