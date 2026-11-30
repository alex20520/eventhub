<?php

declare(strict_types=1);

namespace App\Payment\Integration\Gateway;

/**
 * The POST left EventHub but its result is unknown: a timeout, a transport
 * error, a 5xx answer or an unreadable body. The attempt must be kept for a
 * replay of the exact stored key and body, never treated as a refusal.
 */
final class GatewayOutcomeUnknown extends \RuntimeException
{
}
