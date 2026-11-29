<?php

declare(strict_types=1);

namespace App\Registration\DTO\Input;

use OpenApi\Attributes as OA;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

#[OA\Schema(required: ['name', 'email'], additionalProperties: false)]
final readonly class RegistrationParticipantInputDTO
{
    /**
     * Общая политика приёмки email с генератором Zod (frontend/packages/api/kubb.config.ts).
     * Применяется к значению после trim поверх FILTER_VALIDATE_EMAIL: ASCII-only, без доменных
     * литералов, dot-atom до 64 символов либо непустая кавычковая локальная часть без пробелов,
     * домен с метками до 63 символов и буквенным началом TLD.
     */
    private const EMAIL_PATTERN = '^(?:(?!.{65,}@)[A-Za-z0-9!#$%&\'*+/=?^_`{|}~-]+(?:[.][A-Za-z0-9!#$%&\'*+/=?^_`{|}~-]+)*|"[A-Za-z0-9!#$%&\'*+/=?^_`{|}~@.-]{1,64}")@(?!.*[^.]{64,})[A-Za-z0-9](?:[A-Za-z0-9-]*[A-Za-z0-9])?(?:[.][A-Za-z0-9](?:[A-Za-z0-9-]*[A-Za-z0-9])?)*[.][A-Za-z](?:[A-Za-z0-9-]*[A-Za-z0-9])?$';

    public function __construct(
        #[OA\Property(minLength: 1, maxLength: 200, example: 'Иван Петров')]
        #[Assert\NotBlank(normalizer: 'trim')]
        #[Assert\Length(max: 200)]
        #[Assert\Regex(pattern: '/^[^\x00]*$/', htmlPattern: '^[^\x00]*$')]
        public string $name,
        #[OA\Property(format: 'email', maxLength: 254, description: 'Пробельные символы по краям удаляются перед проверкой email. Принимаются только ASCII-адреса: локальная часть — dot-atom до 64 символов либо непустая кавычковая строка без пробелов, домен — имя с точкой и метками до 63 символов, TLD начинается с буквы, без доменных литералов.')]
        #[Assert\NotBlank(normalizer: 'trim')]
        #[Assert\Length(max: 254)]
        #[Assert\Regex(pattern: '/^[^\x00]*$/', htmlPattern: '^[^\x00]*$')]
        public string $email,
    ) {
    }

    #[Assert\Callback]
    public function validateEmail(ExecutionContextInterface $context): void
    {
        $trimmed = trim($this->email);

        if (false === filter_var($trimmed, FILTER_VALIDATE_EMAIL) || 1 !== preg_match(';'.self::EMAIL_PATTERN.';i', $trimmed)) {
            $context->buildViolation('Укажите корректный email.')->atPath('email')->addViolation();
        }
    }
}
