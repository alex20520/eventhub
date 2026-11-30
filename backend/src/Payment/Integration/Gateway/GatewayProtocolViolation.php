<?php

declare(strict_types=1);

namespace App\Payment\Integration\Gateway;

/**
 * The gateway answered successfully, but its document contradicts the stored
 * attempt: another amount, currency, payment id shape or redirect link. Such an
 * answer is never trusted as a payable result.
 */
final class GatewayProtocolViolation extends \RuntimeException
{
}
