<?php

declare(strict_types=1);

namespace App\Registration\DTO\Output;

use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;

/**
 * Актуальная проекция мероприятия для доступного места: снятие с публикации
 * не скрывает саму запись, поэтому `published` передаётся явно. Последний
 * принятый перенос присоединяется к той же строке события; без записанного
 * переноса поле явно null.
 */
#[OA\Schema(required: ['title', 'startsAt', 'endsAt', 'timezone', 'published', 'lastReschedule', 'url'])]
final readonly class MyRegistrationEventOutputDTO
{
    public function __construct(
        public string $title,
        #[OA\Property(format: 'uri-reference', description: 'Путь актуального события в API каталога. Сохраняет eventId и локаль; доступ к снятому событию повторно проверяет каталог.')]
        public string $url,
        #[OA\Property(format: 'date-time')]
        public string $startsAt,
        #[OA\Property(format: 'date-time')]
        public ?string $endsAt,
        public string $timezone,
        public bool $published,
        #[OA\Property(
            description: 'Последний принятый перенос начала по максимальной принятой версии источника этого события; null без записанного переноса, в том числе для событий до миграции.',
            anyOf: [
                new OA\Schema(ref: new Model(type: MyRegistrationRescheduleOutputDTO::class, name: 'MyRegistrationReschedule')),
                new OA\Schema(type: 'null'),
            ],
        )]
        public ?MyRegistrationRescheduleOutputDTO $lastReschedule,
    ) {
    }

    /**
     * Начало и окончание передаются в поясе мероприятия; локаль меняет только
     * название, а lastReschedule — в поясах собственных принятых снимков.
     *
     * @param array<string, mixed> $row
     */
    public static function fromRow(array $row): self
    {
        $timezone = new \DateTimeZone((string) $row['timezone']);

        return new self(
            title: (string) $row['title'],
            url: '/api/v1/'.$row['locale'].'/events/'.rawurlencode((string) $row['event_id']),
            startsAt: (new \DateTimeImmutable((string) $row['starts_at']))->setTimezone($timezone)->format(\DateTimeInterface::RFC3339),
            endsAt: null === $row['ends_at'] ? null : (new \DateTimeImmutable((string) $row['ends_at']))->setTimezone($timezone)->format(\DateTimeInterface::RFC3339),
            timezone: $timezone->getName(),
            published: in_array($row['published'], [true, 1, '1', 't'], true),
            lastReschedule: MyRegistrationRescheduleOutputDTO::fromRow($row),
        );
    }
}
