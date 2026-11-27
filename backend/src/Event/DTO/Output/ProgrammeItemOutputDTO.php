<?php

declare(strict_types=1);

namespace App\Event\DTO\Output;

use OpenApi\Attributes as OA;

#[OA\Schema(required: ['id', 'startsAt', 'title', 'description'])]
final readonly class ProgrammeItemOutputDTO
{
    public function __construct(
        #[OA\Property(minLength: 1, maxLength: 100)]
        public string $id,
        #[OA\Property(description: 'Programme instant in the event timezone; retains the source offset if the local year is outside 0001..9999 or the historical offset contains seconds.', format: 'date-time')]
        public string $startsAt,
        #[OA\Property(maxLength: 255)]
        public string $title,
        #[OA\Property(maxLength: 500)]
        public ?string $description,
    ) {
    }

    public static function fromSource(array $item, string $locale, string $timezone): self
    {
        $ru = $item['translations']['ru'];
        $requested = $item['translations'][$locale] ?? [];
        $localTime = (new \DateTimeImmutable($item['startsAt']))->setTimezone(new \DateTimeZone($timezone));
        $localYear = (int) $localTime->format('Y');
        $canRepresentLocalTime = $localYear >= 1 && $localYear <= 9999 && 0 === $localTime->getOffset() % 60;

        return new self(
            $item['id'],
            $canRepresentLocalTime ? $localTime->format(\DateTimeInterface::RFC3339) : $item['startsAt'],
            $requested['title'] ?? $ru['title'],
            $requested['description'] ?? $ru['description'] ?? null,
        );
    }
}
