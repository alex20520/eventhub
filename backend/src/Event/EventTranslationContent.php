<?php

declare(strict_types=1);

namespace App\Event;

/**
 * One localized event text. Missing EN fields stay null so the public API can
 * fall back to RU per field.
 */
final readonly class EventTranslationContent
{
    public function __construct(
        public string $locale,
        public ?string $title,
        public ?string $description,
        public ?string $programme,
        public ?string $summary = null,
    ) {
    }
}
