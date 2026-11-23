<?php

declare(strict_types=1);

namespace App\Event\DTO\Output;

final readonly class EventSpeakerOutputDTO
{
    public function __construct(
        public string $sourceId,
        public int $position,
        public string $name,
        public ?string $bioRu,
        public ?string $bioEn,
    ) {}
}
