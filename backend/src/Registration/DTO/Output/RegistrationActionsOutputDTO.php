<?php

declare(strict_types=1);

namespace App\Registration\DTO\Output;

use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;

#[OA\Schema(required: ['cancel', 'pay'])]
final readonly class RegistrationActionsOutputDTO
{
    public function __construct(
        #[OA\Property(ref: new Model(type: RegistrationCancelActionOutputDTO::class, name: 'RegistrationCancelAction'))]
        public RegistrationCancelActionOutputDTO $cancel,
        #[OA\Property(description: 'Продолжение оплаты исходной группы только для её автора; null для остальных пользователей, без данных соседних мест.', anyOf: [new OA\Schema(ref: new Model(type: RegistrationPayActionOutputDTO::class, name: 'RegistrationPayAction')), new OA\Schema(type: 'null')])]
        public ?RegistrationPayActionOutputDTO $pay,
    ) {
    }
}
