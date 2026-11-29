<?php

declare(strict_types=1);

namespace App\Registration\DTO\Output;

use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;

/**
 * Ответ деталей одного места личного кабинета: именованная оболочка вокруг той
 * же модели места, что и в списке, поэтому отдельная схема не дублируется.
 */
#[OA\Schema(required: ['registration'])]
final readonly class MyRegistrationResponseOutputDTO
{
    public function __construct(
        #[OA\Property(ref: new Model(type: MyRegistrationItemOutputDTO::class, name: 'MyRegistrationItem'))]
        public MyRegistrationItemOutputDTO $registration,
    ) {
    }

    /** @param array<string, mixed> $row */
    public static function fromRow(array $row): self
    {
        return new self(MyRegistrationItemOutputDTO::fromRow($row));
    }
}
