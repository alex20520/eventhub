<?php

declare(strict_types=1);

namespace App\Registration\DTO\Input;

use OpenApi\Attributes as OA;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

#[OA\Schema(required: ['name', 'email'], additionalProperties: false)]
final readonly class RegistrationParticipantInputDTO
{
    public function __construct(
        #[OA\Property(minLength: 1, maxLength: 200, example: 'Иван Петров')]
        #[Assert\NotBlank(normalizer: 'trim')]
        #[Assert\Length(max: 200)]
        #[Assert\Regex(pattern: '/^[^\x00]*$/', htmlPattern: '^[^\x00]*$')]
        public string $name,
        #[OA\Property(format: 'email', maxLength: 254, description: 'Пробельные символы по краям удаляются перед проверкой email.')]
        #[Assert\NotBlank(normalizer: 'trim')]
        #[Assert\Length(max: 254)]
        public string $email,
    ) {
    }

    #[Assert\Callback]
    public function validateEmail(ExecutionContextInterface $context): void
    {
        if (false === filter_var(trim($this->email), FILTER_VALIDATE_EMAIL)) {
            $context->buildViolation('Укажите корректный email.')->atPath('email')->addViolation();
        }
    }
}
