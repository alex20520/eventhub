<?php

declare(strict_types=1);

namespace App\Registration;

/**
 * Outcome of the 24-hour window captured at cancellation time.
 *
 * It records the timing fact only: whether the cancellation happened at or
 * before the start minus 24 hours or later. The financial decision additionally
 * needs the actually captured payment time, which belongs to Payment, so this
 * enum never promises a refund by itself.
 */
enum CancellationRefundWindow: string
{
    case AtOrBefore24Hours = 'at_or_before_24h';
    case LessThan24Hours = 'less_than_24h';

    public static function between(\DateTimeImmutable $cancelledAt, \DateTimeImmutable $startsAtAtCancellation): self
    {
        $utc = new \DateTimeZone('UTC');
        $windowClosesAt = $startsAtAtCancellation->setTimezone($utc)->modify('-24 hours');

        return $cancelledAt->setTimezone($utc) <= $windowClosesAt
            ? self::AtOrBefore24Hours
            : self::LessThan24Hours;
    }
}
