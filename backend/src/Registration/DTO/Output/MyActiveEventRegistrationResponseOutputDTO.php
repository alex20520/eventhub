<?php

declare(strict_types=1);

namespace App\Registration\DTO\Output;

use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;

#[OA\Schema(required: ['registration'])]
final readonly class MyActiveEventRegistrationResponseOutputDTO
{
    public function __construct(
        #[OA\Property(ref: new Model(type: MyActiveEventRegistrationOutputDTO::class, name: 'MyActiveEventRegistration'), nullable: true)]
        public ?MyActiveEventRegistrationOutputDTO $registration,
    ) {
    }
}
