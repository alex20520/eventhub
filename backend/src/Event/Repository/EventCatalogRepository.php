<?php

declare(strict_types=1);

namespace App\Event\Repository;

use App\Registration\Repository\SeatLedger;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;

final readonly class EventCatalogRepository
{
    public function __construct(private Connection $connection)
    {
    }

    /** @return list<array<string, mixed>> */
    public function page(int $limit, int $offset, ?string $city, ?string $topic, ?string $dateFrom, ?string $dateTo, string $locale): array
    {
        $occupied = str_replace('?', 'instant.at', SeatLedger::OCCUPIED);
        $predicates = ['published'];
        $parameters = [];
        foreach (['city_code' => $city, 'topic_code' => $topic] as $column => $value) {
            if ('' === $value) {
                $predicates[] = 'false';
            } elseif (null !== $value) {
                $predicates[] = "$column = ?";
                $parameters[] = $value;
            }
        }
        foreach (['>=' => $dateFrom, '<=' => $dateTo] as $comparison => $date) {
            if (null !== $date) {
                $predicates[] = "(starts_at AT TIME ZONE timezone)::date $comparison CAST(? AS date)";
                $parameters[] = $date;
            }
        }
        $title = "CASE WHEN ru.event_id IS NULL THEN e.title ELSE COALESCE(ru.title, '') END";
        $description = "CASE WHEN ru.event_id IS NULL THEN e.description ELSE COALESCE(ru.description, '') END";
        if ('en' === $locale) {
            $title = "COALESCE(en.title, $title)";
            $description = "COALESCE(en.description, $description)";
        }
        $where = implode(' AND ', $predicates);

        return $this->connection->fetchAllAssociative(
            "WITH instant AS MATERIALIZED (SELECT date_trunc('second', clock_timestamp()) AS at),
             matches AS (
                SELECT source_id, $title AS title, $description AS description, starts_at, timezone, price_amount_minor, price_currency,
                    published, capacity, registration_opens_at, sync_status
                FROM event_content e
                LEFT JOIN event_translation ru ON ru.event_id = e.source_id AND ru.locale = 'ru'
                LEFT JOIN event_translation en ON en.event_id = e.source_id AND en.locale = 'en'
                WHERE $where
             )
             SELECT items.*, totals.total_items, instant.at AS calculated_at,
                 (SELECT count(*) FROM registration WHERE event_id = items.source_id AND $occupied) AS occupied
             FROM (SELECT count(*) AS total_items FROM matches) totals
             CROSS JOIN instant
             LEFT JOIN LATERAL (
                SELECT * FROM matches ORDER BY starts_at, source_id LIMIT ? OFFSET ?
             ) items ON true
             ORDER BY items.starts_at, items.source_id",
            [...$parameters, $limit, $offset],
            [...array_fill(0, count($parameters), ParameterType::STRING), ParameterType::INTEGER, ParameterType::INTEGER],
        );
    }
}
