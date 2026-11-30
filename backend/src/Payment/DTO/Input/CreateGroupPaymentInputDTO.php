<?php

declare(strict_types=1);

namespace App\Payment\DTO\Input;

use OpenApi\Attributes as OA;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Strict command body for creating a group payment.
 *
 * Only the expected composition version is accepted. Amount, currency, author
 * and seat prices are server-side snapshots and can never be supplied by the
 * caller.
 */
#[OA\Schema(required: ['paymentVersion'], additionalProperties: false)]
final readonly class CreateGroupPaymentInputDTO
{
    public function __construct(
        #[Assert\NotNull]
        #[Assert\Type('integer')]
        #[Assert\Positive]
        #[OA\Property(
            description: 'Версия оплачиваемого состава группы, прочитанная клиентом. Старая версия не начинает оплату новой.',
            type: 'integer',
            minimum: 1,
            example: 1,
        )]
        public mixed $paymentVersion,
    ) {
    }
}
