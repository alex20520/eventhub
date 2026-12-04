<?php

declare(strict_types=1);

namespace App\Registration\DTO\Input;

use OpenApi\Attributes as OA;
use Symfony\Component\Serializer\Attribute\SerializedName;
use Symfony\Component\Validator\Constraints as Assert;

final readonly class CabinetEventsInputDTO
{
    public const array PERIODS = ['current', 'past', 'cancelled'];

    public function __construct(
        #[OA\Property(type: 'string', pattern: '^[0-9]+$', default: '1')]
        #[Assert\Sequentially([new Assert\Type('string'), new Assert\NotBlank(), new Assert\Regex('/\A[0-9]+\z/'), new Assert\Range(min: 1, max: 2147483647)])]
        public mixed $page = '1',
        #[SerializedName('page_size')]
        #[OA\Property(type: 'string', pattern: '^[0-9]+$', default: '20')]
        #[Assert\Sequentially([new Assert\Type('string'), new Assert\NotBlank(), new Assert\Regex('/\A[0-9]+\z/'), new Assert\Range(min: 1, max: 100)])]
        public mixed $pageSize = '20',
        #[OA\Property(type: 'string', enum: self::PERIODS, default: 'current')]
        #[Assert\Sequentially([new Assert\Type('string'), new Assert\Choice(choices: self::PERIODS)])]
        public mixed $period = 'current',
    ) {
    }
}
