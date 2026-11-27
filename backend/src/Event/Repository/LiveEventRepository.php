<?php

declare(strict_types=1);

namespace App\Event\Repository;

use App\Event\EventContent;
use App\Event\EventTranslationContent;
use App\Event\RelatedSpeaker;
use App\Event\SpeakerContent;
use App\Event\VenueContent;
use App\Registration\Availability;
use App\Registration\LockedEvent;
use App\Registration\Repository\SeatLedger;
use Doctrine\DBAL\Connection;

/** One PostgreSQL statement gives content and occupancy the same MVCC snapshot. */
final readonly class LiveEventRepository
{
    public function __construct(private Connection $connection)
    {
    }

    public function find(string $sourceId): ?EventContent
    {
        $occupied = str_replace('?', 'instant.at', SeatLedger::OCCUPIED);
        $row = $this->connection->fetchAssociative(
            "WITH instant AS MATERIALIZED (SELECT date_trunc('second', clock_timestamp()) AS at)
             SELECT e.*, instant.at AS calculated_at, a.organizer_source_id,
                 (SELECT count(*) FROM registration WHERE event_id = e.source_id AND $occupied) AS occupied,
                 COALESCE((SELECT json_agg(t) FROM event_translation t WHERE t.event_id = e.source_id), '[]') AS translations,
                 (SELECT row_to_json(v) FROM venue v WHERE v.source_id = e.venue_id) AS venue,
                 COALESCE((SELECT json_agg(speaker_row ORDER BY speaker_row.position)
                     FROM (SELECT s.*, es.position FROM event_speaker es JOIN speaker s ON s.source_id = es.speaker_id
                           WHERE es.event_id = e.source_id) speaker_row), '[]') AS speakers
             FROM event_content e CROSS JOIN instant
             LEFT JOIN organizer_assignment a ON a.event_id = e.source_id WHERE e.source_id = ?",
            [$sourceId],
        );
        if (false === $row) {
            return null;
        }
        $translations = [];
        foreach (json_decode($row['translations'], true, 512, JSON_THROW_ON_ERROR) as $translation) {
            $translations[$translation['locale']] = new EventTranslationContent($translation['locale'], $translation['title'], $translation['description'], $translation['programme'], $translation['summary']);
        }
        $translations['ru'] ??= new EventTranslationContent('ru', $row['title'], $row['description'], null, $row['summary']);
        $venue = null === $row['venue'] ? null : json_decode($row['venue'], true, 512, JSON_THROW_ON_ERROR);
        $event = LockedEvent::fromRow($row, new \DateTimeImmutable($row['calculated_at']));

        return new EventContent(
            sourceId: $sourceId,
            sourceVersion: (int) $row['source_version'],
            published: $event->published,
            startsAt: $event->startsAt,
            timezone: $event->timezone,
            capacity: $event->capacity,
            format: $row['format'],
            cityCode: $row['city_code'],
            topicCode: $row['topic_code'],
            priceAmountMinor: $event->priceAmountMinor,
            priceCurrency: $event->priceCurrency,
            registrationOpensAt: $event->registrationOpensAt,
            organizerId: $row['organizer_source_id'],
            coverImageUrl: $row['cover_image_url'],
            translations: $translations,
            venue: null === $venue ? null : new VenueContent($venue['source_id'], (int) $venue['source_version'], $venue['name'], $venue['city_code'], $venue['address'], $venue['timezone'], $venue['name_en'], $venue['address_en']),
            speakers: array_map(static fn (array $speaker): RelatedSpeaker => new RelatedSpeaker((int) $speaker['position'], new SpeakerContent(
                $speaker['source_id'], (int) $speaker['source_version'], $speaker['name'], $speaker['bio_ru'], $speaker['bio_en'], $speaker['photo_url'], $speaker['name_en'],
            )), json_decode($row['speakers'], true, 512, JSON_THROW_ON_ERROR)),
            availability: Availability::calculate($event, (int) $row['occupied']),
            programmeItems: null === $row['programme_items'] ? null : json_decode($row['programme_items'], true, 512, JSON_THROW_ON_ERROR),
            endsAt: null === $row['ends_at'] ? null : new \DateTimeImmutable($row['ends_at']),
        );
    }
}
