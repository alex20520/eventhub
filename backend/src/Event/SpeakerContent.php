<?php

declare(strict_types=1);

namespace App\Event;

/** Immutable speaker data shared between the Bitrix adapter, import and projections. */
final readonly class SpeakerContent
{
    public function __construct(
        public string $sourceId,
        public int $sourceVersion,
        public string $name,
        public ?string $bioRu,
        public ?string $bioEn,
        public ?string $photoUrl,
        public ?string $nameEn = null,
        public bool $nameEnProvided = true,
    ) {
    }
}
