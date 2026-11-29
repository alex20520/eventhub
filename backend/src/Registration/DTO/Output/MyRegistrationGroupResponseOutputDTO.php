<?php

declare(strict_types=1);

namespace App\Registration\DTO\Output;

use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;

/**
 * Ответ деталей группы личного кабинета: именованная оболочка вокруг модели
 * группы, поэтому состав и суммы не дублируются в других схемах.
 */
#[OA\Schema(required: ['group'])]
final readonly class MyRegistrationGroupResponseOutputDTO
{
    public function __construct(
        #[OA\Property(ref: new Model(type: MyRegistrationGroupOutputDTO::class, name: 'MyRegistrationGroup'))]
        public MyRegistrationGroupOutputDTO $group,
    ) {
    }

    /** @param non-empty-list<array<string, mixed>> $rows */
    public static function fromRows(array $rows): self
    {
        return new self(MyRegistrationGroupOutputDTO::fromRows($rows));
    }
}
