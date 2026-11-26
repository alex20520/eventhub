<?php

declare(strict_types=1);

namespace App\Event\DTO\Input;

use OpenApi\Attributes as OA;
use Symfony\Component\Validator\Constraints as Assert;

final readonly class EventDetailsInputDTO
{
    public function __construct(
        #[OA\Property(type: 'string', enum: ['ru', 'en'])]
        #[Assert\Choice(choices: ['ru', 'en'])]
        public mixed $locale = 'ru',
    ) {
    }
}
