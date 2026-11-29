<?php

declare(strict_types=1);

namespace App\Registration\DTO\Output;

use OpenApi\Attributes as OA;

/**
 * Актуальная проекция мероприятия для доступного места: снятие с публикации
 * не скрывает саму запись, поэтому `published` передаётся явно.
 */
#[OA\Schema(required: ['title', 'startsAt', 'endsAt', 'timezone', 'published'])]
final readonly class MyRegistrationEventOutputDTO
{
    public function __construct(
        public string $title,
        #[OA\Property(format: 'date-time')]
        public string $startsAt,
        #[OA\Property(format: 'date-time')]
        public ?string $endsAt,
        public string $timezone,
        public bool $published,
    ) {
    }

    /**
     * Моменты передаются в поясе мероприятия; локаль меняет только название.
     *
     * @param array<string, mixed> $row
     */
    public static function fromRow(array $row): self
    {
        $timezone = new \DateTimeZone((string) $row['timezone']);

        return new self(
            title: (string) $row['title'],
            startsAt: (new \DateTimeImmutable((string) $row['starts_at']))->setTimezone($timezone)->format(\DateTimeInterface::RFC3339),
            endsAt: null === $row['ends_at'] ? null : (new \DateTimeImmutable((string) $row['ends_at']))->setTimezone($timezone)->format(\DateTimeInterface::RFC3339),
            timezone: $timezone->getName(),
            published: in_array($row['published'], [true, 1, '1', 't'], true),
        );
    }
}
