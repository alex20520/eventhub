<?php

declare(strict_types=1);

namespace App\Registration\DTO\Output;

use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;

#[OA\Schema(required: ['cancel'])]
final readonly class RegistrationActionsOutputDTO
{
    public function __construct(
        #[OA\Property(ref: new Model(type: RegistrationCancelActionOutputDTO::class, name: 'RegistrationCancelAction'))]
        public RegistrationCancelActionOutputDTO $cancel,
    ) {
    }
}
