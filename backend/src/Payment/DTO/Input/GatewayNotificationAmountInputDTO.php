<?php

declare(strict_types=1);

namespace App\Payment\DTO\Input;

use App\Payment\Integration\Gateway\GatewayAmount;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * The exact money member of a signed notification.
 *
 * The constraints are the shared wire patterns of the gateway integration, so a
 * notification accepts precisely the amounts and currencies a creation answer
 * accepts; the value is still converted into integer minor units by the same
 * parser before anything is stored.
 */
final readonly class GatewayNotificationAmountInputDTO
{
    public function __construct(
        #[Assert\NotBlank]
        #[Assert\Regex(GatewayAmount::PATTERN)]
        public string $value,
        #[Assert\NotBlank]
        #[Assert\Regex(GatewayAmount::CURRENCY_PATTERN)]
        public string $currency,
    ) {
    }
}
