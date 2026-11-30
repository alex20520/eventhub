<?php

declare(strict_types=1);

namespace App\Payment\Integration\Gateway;

/**
 * A 4xx answer to a payment creation or replay.
 *
 * This is deliberately not a refusal fact: a proxy, rate limiter or an earlier
 * attempt may have produced the answer without disproving that a previous POST
 * committed. The caller keeps the attempt, its key and its exact body for
 * recovery instead of releasing the offer and allowing a second charge.
 */
final class GatewayHttpRejection extends \RuntimeException
{
    public function __construct(
        public readonly int $httpStatus,
        string $message,
    ) {
        parent::__construct($message);
    }
}
