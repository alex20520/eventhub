<?php

declare(strict_types=1);

namespace App\Registration\DTO\Output;

use App\Registration\CancellationResult;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;

/** Ответ команды отмены: именованная оболочка вокруг принятого решения. */
#[OA\Schema(required: ['cancellation'])]
final readonly class CancelRegistrationResponseOutputDTO
{
    public function __construct(
        #[OA\Property(ref: new Model(type: RegistrationCancellationOutputDTO::class, name: 'RegistrationCancellation'))]
        public RegistrationCancellationOutputDTO $cancellation,
    ) {
    }

    public static function fromResult(CancellationResult $result): self
    {
        return new self(RegistrationCancellationOutputDTO::fromResult($result));
    }
}
