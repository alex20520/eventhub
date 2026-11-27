<?php

declare(strict_types=1);

namespace App\Event;

use App\Event\DTO\Output\EventAvailabilityOutputDTO;
use App\Event\DTO\Output\EventCatalogItemOutputDTO;
use App\Event\DTO\Output\EventCatalogPaginationOutputDTO;
use App\Event\DTO\Output\EventCatalogResponseOutputDTO;
use App\Event\DTO\Output\EventCatalogFiltersOutputDTO;
use App\Event\Repository\EventCatalogRepository;
use App\Registration\Availability;
use App\Registration\LockedEvent;

final readonly class ListEvents
{
    public function __construct(private EventCatalogRepository $events)
    {
    }

    public function list(int $page, ?string $city, ?string $topic, ?string $dateFrom, ?string $dateTo, string $locale, string $query, bool $availableOnly, int $pageSize): EventCatalogResponseOutputDTO
    {
        $rows = $this->events->page($pageSize, ($page - 1) * $pageSize, $city, $topic, $dateFrom, $dateTo, $locale, $query, $availableOnly);
        $items = [];
        foreach ($rows as $row) {
            if (null !== $row['source_id']) {
                $event = LockedEvent::fromRow($row, new \DateTimeImmutable($row['calculated_at']));
                $price = $event->priceAmountMinor ?? 0;
                $items[] = new EventCatalogItemOutputDTO(
                    $row['source_id'],
                    $row['title'],
                    $row['description'],
                    $event->startsAt->setTimezone(new \DateTimeZone($event->timezone))->format(\DateTimeInterface::RFC3339),
                    $row['timezone'],
                    $price <= 9007199254740991 ? $price : (string) $price,
                    0 === $price ? null : $event->priceCurrency,
                    EventAvailabilityOutputDTO::fromAvailability(Availability::calculate($event, (int) $row['occupied'])),
                    ClassificationLabels::resolve('city', $row['city_code'], $locale),
                    ClassificationLabels::resolve('topic', $row['topic_code'], $locale),
                    $row['ends_at'] === null ? null : (new \DateTimeImmutable($row['ends_at']))->setTimezone(new \DateTimeZone($event->timezone))->format(\DateTimeInterface::RFC3339),
                );
            }
        }

        $codes = $this->events->classificationCodes();

        return new EventCatalogResponseOutputDTO(
            $items,
            new EventCatalogPaginationOutputDTO($page, (int) $rows[0]['total_items'], $pageSize),
            new EventCatalogFiltersOutputDTO(
                ClassificationLabels::choices('city', array_column($codes, 'city_code'), $locale),
                ClassificationLabels::choices('topic', array_column($codes, 'topic_code'), $locale),
            ),
        );
    }
}
