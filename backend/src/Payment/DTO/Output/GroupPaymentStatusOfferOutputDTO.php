<?php

declare(strict_types=1);

namespace App\Payment\DTO\Output;

use OpenApi\Attributes as OA;

/**
 * The one payable offer of the current composition.
 *
 * The object is returned only for the attempt that is offered for the group's
 * current composition version, while its original hold deadline is active, its
 * gateway payment is still waiting for the payer, payable seats remain and no
 * attempt of the group is accounted, uncertain, `created` or already paid. The
 * link belongs to that offered attempt even when the visible financial fact is
 * another attempt of the group. `null` says that the checkout must not send the
 * payer to the gateway; reading the status never creates, recovers or polls a
 * payment to fill this in.
 */
#[OA\Schema(required: ['paymentId', 'redirectUrl'])]
final readonly class GroupPaymentStatusOfferOutputDTO
{
    public function __construct(
        #[OA\Property(format: 'uuid', description: 'Попытка, которой принадлежит ссылка. Это всегда предлагаемая попытка текущей версии состава.')]
        public string $paymentId,
        #[OA\Property(format: 'uri', description: 'Ссылка на страницу оплаты шлюза для предлагаемой попытки. Платёж по ней ещё не подтверждён.')]
        public string $redirectUrl,
    ) {
    }
}
