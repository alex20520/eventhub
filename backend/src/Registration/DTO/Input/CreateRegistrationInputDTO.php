<?php

declare(strict_types=1);

namespace App\Registration\DTO\Input;

use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

#[OA\Schema(required: ['eventId', 'participants'], additionalProperties: false)]
final readonly class CreateRegistrationInputDTO
{
    /** @param list<RegistrationParticipantInputDTO> $participants */
    public function __construct(
        #[Assert\NotBlank(normalizer: 'trim')]
        #[Assert\Length(max: 100)]
        #[Assert\Regex(pattern: '/^[^\x00]*$/', htmlPattern: '^[^\x00]*$')]
        #[OA\Property(example: '42', minLength: 1, maxLength: 100)]
        public string $eventId,
        #[Assert\Count(min: 1, max: 5)]
        #[Assert\All([new Assert\Type(RegistrationParticipantInputDTO::class)])]
        #[Assert\Valid]
        #[OA\Property(type: 'array', minItems: 1, maxItems: 5, items: new OA\Items(ref: new Model(type: RegistrationParticipantInputDTO::class, name: 'RegistrationParticipantRequest')))]
        public array $participants,
        #[Assert\Choice(choices: ['self', 'group'])]
        #[OA\Property(type: 'string', enum: ['self', 'group'], nullable: false)]
        public ?string $registrationMode = null,
    ) {
    }

    #[Assert\Callback]
    public function validateList(ExecutionContextInterface $context): void
    {
        if (!array_is_list($this->participants)) {
            $context->buildViolation('Participants must be a list.')->atPath('participants')->addViolation();
        }
    }
}
