<?php

declare(strict_types=1);

namespace App\Event\DTO\Output;

use OpenApi\Attributes as OA;

#[OA\Schema(required: ['code', 'name'])]
final readonly class EventClassificationOutputDTO
{
    public function __construct(public string $code, public string $name)
    {
    }
}
