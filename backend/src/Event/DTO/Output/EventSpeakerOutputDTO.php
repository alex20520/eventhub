<?php

declare(strict_types=1);

namespace App\Event\DTO\Output;

use OpenApi\Attributes as OA;

#[OA\Schema(required: ['sourceId', 'position', 'name', 'bio'])]
final readonly class EventSpeakerOutputDTO
{
    public function __construct(
        public string $sourceId,
        public int $position,
        public string $name,
        public ?string $bioRu,
        public ?string $bioEn,
        public ?string $bio,
    ) {}
}
