<?php

declare(strict_types=1);

namespace App\Event\DTO\Input;

use OpenApi\Attributes as OA;
use Symfony\Component\Serializer\Attribute\SerializedName;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

final readonly class EventCatalogInputDTO
{
    public const int DEFAULT_PAGE_SIZE = 20;

    public function __construct(
        #[OA\Property(type: 'string', pattern: '^[0-9]+$')]
        #[Assert\Sequentially([
            new Assert\Type('string'),
            new Assert\NotBlank(),
            new Assert\Regex('/\A[0-9]+\z/'),
            new Assert\Range(min: 1, max: 2147483647),
        ])]
        public mixed $page = '1',
        #[OA\Property(type: 'string')]
        #[Assert\Type('string')]
        public mixed $city = null,
        #[OA\Property(type: 'string')]
        #[Assert\Type('string')]
        public mixed $topic = null,
        #[SerializedName('date_from')]
        #[OA\Property(type: 'string', format: 'date')]
        #[Assert\Sequentially([
            new Assert\Type('string'),
            new Assert\NotBlank(allowNull: true),
            new Assert\Regex('/\A[0-9]{4}-[0-9]{2}-[0-9]{2}\z/'),
            new Assert\Date(),
        ])]
        public mixed $dateFrom = null,
        #[SerializedName('date_to')]
        #[OA\Property(type: 'string', format: 'date')]
        #[Assert\Sequentially([
            new Assert\Type('string'),
            new Assert\NotBlank(allowNull: true),
            new Assert\Regex('/\A[0-9]{4}-[0-9]{2}-[0-9]{2}\z/'),
            new Assert\Date(),
        ])]
        public mixed $dateTo = null,
        #[OA\Property(type: 'string', enum: ['ru', 'en'])]
        #[Assert\Choice(choices: ['ru', 'en'])]
        public mixed $locale = 'ru',
        #[OA\Property(type: 'string')]
        #[Assert\Type('string')]
        public mixed $query = '',
        #[SerializedName('available_only')]
        #[OA\Property(type: 'boolean', enum: [true, false], default: false)]
        #[Assert\AtLeastOneOf([
            new Assert\Type('bool'),
            new Assert\Choice(choices: ['true', 'false']),
        ])]
        public mixed $availableOnly = false,
        #[SerializedName('page_size')]
        #[OA\Property(type: 'string', pattern: '^[0-9]+$', default: '20')]
        #[Assert\Sequentially([
            new Assert\Type('string'),
            new Assert\NotBlank(),
            new Assert\Regex('/\A[0-9]+\z/'),
            new Assert\Range(min: 1, max: 2147483647),
        ])]
        public mixed $pageSize = '20',
    ) {
    }

    public function page(): int
    {
        return (int) $this->page;
    }

    public function pageSize(): int
    {
        return (int) $this->pageSize;
    }

    #[Assert\Callback]
    public function validateDateRange(ExecutionContextInterface $context): void
    {
        if (is_string($this->dateFrom) && is_string($this->dateTo) && $this->dateFrom > $this->dateTo) {
            $context->buildViolation('The end date must not precede the start date.')->atPath('dateTo')->addViolation();
        }
    }

    public function availableOnly(): bool
    {
        return true === $this->availableOnly || 'true' === $this->availableOnly;
    }
}
