<?php

declare(strict_types=1);

namespace App\Event;

use App\Event\Entity\Event;
use App\Event\Entity\EventReschedule;
use App\Event\Entity\EventSpeaker;
use App\Event\Entity\Speaker;
use App\Event\Entity\Venue;
use App\Event\Integration\Bitrix\EventData;
use App\Event\Occupancy;
use App\Identity\Entity\OrganizerAssignment;
use App\Notification\RescheduleNotices;
use App\Registration\Repository\SeatLedger;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Applies one snapshot under the event row lock: version check, shared-object
 * freshness, translations, speaker links and publication state in a single
 * unit of work. The caller owns the transaction boundary; the only flush this
 * class issues is the intermediate one that executes speaker-link deletions
 * before their replacements are inserted (see replaceSpeakerLinks()).
 *
 * An accepted start-time move is turned into a stored reschedule and its
 * participant notices in that same unit of work: the letter tasks are written
 * with the import's own connection, so a failed batch removes the content, the
 * move and the tasks together, and no SMTP call happens inside the transaction.
 * The producer is optional only for fact-only callers; the application container
 * always injects it, and SyncEvents keeps it across an EntityManager reset.
 */
final readonly class ImportEvent
{
    public const APPLIED = 'applied';
    public const STALE = 'stale';
    public const INVALID = 'invalid';

    private Occupancy $occupancy;

    public function __construct(
        private EntityManagerInterface $entityManager,
        ?Occupancy $occupancy = null,
        private ?RescheduleNotices $notices = null,
    ) {
        $this->occupancy = $occupancy ?? new SeatLedger($entityManager->getConnection());
    }

    /**
     * Rebuild the importer on another unit of work while keeping the same
     * collaborators. Used after a failed flush closed the EntityManager: the
     * rebuilt importer must not quietly lose the reschedule notice producer and
     * with it the configured email queue.
     */
    public function withEntityManager(EntityManagerInterface $entityManager): self
    {
        return new self($entityManager, $this->occupancy, $this->notices);
    }

    /**
     * Load the event and take a PostgreSQL write lock on its row. Must run in
     * an active transaction; the same lock is used by registration flows.
     * The lookup goes through this entity manager directly so that every
     * instance rebuilt after a failed flush stays bound to its own unit of
     * work (a container repository would hydrate into a different one).
     */
    private function lockBySourceId(string $sourceId): ?Event
    {
        if (!$this->entityManager->getConnection()->isTransactionActive()) {
            throw new \LogicException('Event imports must run in a transaction');
        }

        return $this->entityManager->find(Event::class, $sourceId, LockMode::PESSIMISTIC_WRITE);
    }

    /** @param array<string, mixed> $item raw snapshot from the source */
    public function apply(array $item): string
    {
        try {
            $data = EventData::validate($item);
        } catch (\UnexpectedValueException $exception) {
            return $this->recordInvalidSnapshot($item, $exception->getMessage());
        }

        $event = $this->lockBySourceId($data['sourceId']);
        if (null !== $event && $data['sourceVersion'] <= $event->getSourceVersion()) {
            // Stale or repeated version: the current projection stays untouched.
            return self::STALE;
        }

        $endsAt = array_key_exists('endsAt', $data) ? $data['endsAt'] : $event?->getEndsAt();
        if ($endsAt !== null && $endsAt <= $data['startsAt']) {
            return $this->recordInvalidSnapshot($item, 'Invalid event content: endsAt: must be after startsAt after merging the stored interval');
        }

        // The merged translations of this accepted snapshot are needed twice:
        // the move freezes the title of its own snapshot into the letter
        // payload before the content is overwritten.
        $translations = $this->buildTranslations($data['translations'], $event?->toContent()->translations ?? []);

        if (null !== $event) {
            // Under the event row lock, with a validated and accepted version:
            // the stored projection still holds the previous start here.
            $this->recordReschedule($event, $data, $translations);
        }

        $content = new EventContent(
            sourceId: $data['sourceId'],
            sourceVersion: $data['sourceVersion'],
            published: $data['published'],
            startsAt: $data['startsAt'],
            timezone: $data['timezone'],
            capacity: $data['capacity'],
            format: $data['format'],
            cityCode: $data['cityCode'],
            topicCode: $data['topicCode'],
            priceAmountMinor: $data['priceAmountMinor'],
            priceCurrency: $data['priceCurrency'],
            registrationOpensAt: $data['registrationOpensAt'],
            organizerId: $data['organizerId'],
            coverImageUrl: $data['coverImageUrl'],
            translations: $translations,
            venue: null === $data['venue'] ? null : new VenueContent(
                sourceId: $data['venue']['sourceId'],
                sourceVersion: $data['venue']['sourceVersion'],
                name: $data['venue']['name'],
                cityCode: $data['venue']['cityCode'],
                address: $data['venue']['address'],
                timezone: $data['venue']['timezone'],
                nameEn: $data['venue']['nameEn'] ?? null,
                addressEn: $data['venue']['addressEn'] ?? null,
                nameEnProvided: array_key_exists('nameEn', $data['venue']),
                addressEnProvided: array_key_exists('addressEn', $data['venue']),
            ),
            speakers: array_map(
                static fn (array $related): RelatedSpeaker => new RelatedSpeaker(
                    position: $related['position'],
                    speaker: new SpeakerContent(
                        sourceId: $related['sourceId'],
                        sourceVersion: $related['sourceVersion'],
                        name: $related['name'],
                        bioRu: $related['bioRu'],
                        bioEn: $related['bioEn'],
                        photoUrl: $related['photoUrl'],
                        nameEn: $related['nameEn'] ?? null,
                        nameEnProvided: array_key_exists('nameEn', $related),
                    ),
                ),
                $data['speakers'],
            ),
            programmeItems: array_key_exists('programmeItems', $data) ? $data['programmeItems'] : $event?->getProgrammeItems(),
            endsAt: $endsAt,
        );

        $previousCapacity = $event?->getCapacity();
        if (null === $event) {
            $event = new Event($content);
            $this->entityManager->persist($event);
        } else {
            $event->updateContent($content);
        }

        // Shared objects keep their own versions: a delayed snapshot carrying an
        // older version must not overwrite fresher stored data.
        $event->setVenue(null === $content->venue ? null : $this->applySharedVenue($content->venue));

        foreach ($content->speakers as $related) {
            $this->applySharedSpeaker($related->speaker);
        }
        $this->replaceSpeakerLinks($event, $content->speakers);

        $event->replaceTranslations($content->translations);
        $this->applyOrganizerAssignment($event, $data['organizerId']);
        $this->applyCapacityGuard($event, $previousCapacity);

        return self::APPLIED;
    }

    /**
     * Persist one accepted start-time move of an existing event. The snapshot
     * has already passed validation and the source-version check, so repeated,
     * stale and invalid versions never reach this point. Only the absolute
     * instant is compared: a content, speaker or timezone-representation change
     * that keeps the same moment is not a reschedule. Both timezones come from
     * the accepted snapshots, so a later timezone-only edit cannot rewrite them.
     *
     * The row and the participant notices are written in the caller's batch
     * transaction and are removed with it on rollback.
     *
     * @param array<string, mixed>                    $data         validated snapshot
     * @param array<string, EventTranslationContent> $translations merged translations of that snapshot
     */
    private function recordReschedule(Event $event, array $data, array $translations): void
    {
        $oldStartsAt = $event->getStartsAt();
        $newStartsAt = $data['startsAt'];
        if ($oldStartsAt->format('U.u') === $newStartsAt->format('U.u')) {
            return;
        }

        $reschedule = new EventReschedule(
            rescheduleId: (string) $this->entityManager->getConnection()->fetchOne('SELECT gen_random_uuid()'),
            event: $event,
            sourceVersion: $data['sourceVersion'],
            oldStartsAt: $oldStartsAt,
            newStartsAt: $newStartsAt,
            oldTimezone: $event->getTimezone(),
            newTimezone: $data['timezone'],
        );
        $this->entityManager->persist($reschedule);

        // One task per participant seat that is still active at the accepted
        // moment, in the same unit of work as the move and the new content.
        // The title comes from this snapshot's merged translations, so a later
        // content import or another move cannot rewrite this letter.
        $this->notices?->record($reschedule, (string) ($translations['ru']?->title ?? ''));
    }

    /** Requires the event row lock shared with registration writes. */
    private function applyCapacityGuard(Event $event, ?int $previousCapacity): void
    {
        $capacity = $event->getCapacity();
        $occupied = $this->occupancy->occupiedSeats($event->getSourceId());

        if ($occupied > $capacity) {
            $event->recordCapacityConflict([
                'reason' => 'capacity_below_occupancy',
                'capacity' => $capacity,
                'occupied' => $occupied,
            ], new \DateTimeImmutable());

            return;
        }

        if ($previousCapacity !== $capacity) {
            $event->clearCapacityConflict();
        }
    }

    /** @param array<string, mixed> $item */
    private function recordInvalidSnapshot(array $item, string $diagnostic): string
    {
        $sourceId = is_string($item['sourceId'] ?? null) ? $item['sourceId'] : '';
        $version = EventData::integerOrNull($item['sourceVersion'] ?? null);

        if ('' === $sourceId || null === $version) {
            // Not attributable to a known event row; the batch report carries it.
            return self::INVALID;
        }

        $event = $this->lockBySourceId($sourceId);
        if (null !== $event && $version > $event->getSourceVersion()) {
            $event->recordInvalidSnapshot($version, $diagnostic);
        }

        return self::INVALID;
    }

    /**
     * Organizer assignment projection in Identity: a repeat keeps the row,
     * a change replaces the user, a missing value removes the assignment.
     * Stale snapshots never reach this point, so an old version cannot
     * regress a newer assignment.
     */
    private function applyOrganizerAssignment(Event $event, ?string $organizerId): void
    {
        $existing = $this->entityManager->find(OrganizerAssignment::class, $event->getSourceId());

        if (null === $organizerId) {
            if (null !== $existing) {
                $this->entityManager->remove($existing);
            }

            return;
        }

        if (null === $existing) {
            $this->entityManager->persist(new OrganizerAssignment($event, $organizerId));
        } elseif ($existing->getOrganizerSourceId() !== $organizerId) {
            $existing->setOrganizerSourceId($organizerId);
        }
    }

    /**
     * Speaker links are swapped in two phases so a reorder such as [A,B] to
     * [B,A] never meets the UNIQUE (event_id, position) constraint: all old
     * rows are deleted and flushed first, then the new rows are inserted.
     * Both phases run inside the caller's transaction, so no intermediate
     * state is ever visible outside of it.
     *
     * @param list<RelatedSpeaker> $speakers
     */
    private function replaceSpeakerLinks(Event $event, array $speakers): void
    {
        $existing = [];
        foreach ($event->getSpeakers() as $link) {
            $existing[$link->getSpeaker()->getSourceId()] = $link->getPosition();
        }
        ksort($existing);

        $desired = [];
        foreach ($speakers as $related) {
            $desired[$related->speaker->sourceId] = $related->position;
        }
        ksort($desired);

        if ($existing === $desired) {
            // Same speakers at the same positions: nothing to change.
            return;
        }

        $removed = false;
        foreach ($event->getSpeakers()->toArray() as $link) {
            $event->getSpeakers()->removeElement($link);
            $removed = true;
        }
        if ($removed) {
            // Execute the deletions now; otherwise Doctrine would insert the
            // new rows before deleting the old ones and collide on
            // (event_id, position).
            $this->entityManager->flush();
        }

        foreach ($speakers as $related) {
            // applySharedSpeaker() already found or persisted every speaker in
            // this unit of work, so the identity map resolves each one here.
            $speaker = $this->entityManager->find(Speaker::class, $related->speaker->sourceId);
            if (null === $speaker) {
                throw new \RuntimeException('Speaker '.$related->speaker->sourceId.' is missing from the unit of work');
            }
            $event->getSpeakers()->add(new EventSpeaker($event, $speaker, $related->position));
        }
    }

    private function applySharedVenue(VenueContent $content): Venue
    {
        $existing = $this->entityManager->find(Venue::class, $content->sourceId);
        if (null === $existing) {
            // Concurrent creation of the same ID is resolved by the batch retry:
            // the loser sees a unique violation, rolls back and re-reads the row.
            $existing = new Venue($content);
            $this->entityManager->persist($existing);

            return $existing;
        }
        if ($content->sourceVersion <= $existing->getSourceVersion()) {
            // A delayed snapshot never overwrites fresher stored data.
            return $existing;
        }

        // Atomic compare-and-update by ID: the version guard lives in the SQL,
        // so a concurrent import that commits a newer version in between makes
        // this statement a no-op instead of a lost update.
        if ($this->entityManager->getUnitOfWork()->isScheduledForInsert($existing)) {
            $existing->updateContent($content);

            return $existing;
        }

        $this->entityManager->getConnection()->executeStatement(
            'UPDATE venue SET source_version = ?, name = ?, city_code = ?, address = ?, timezone = ?,'
            .' name_en = CASE WHEN CAST(? AS boolean) THEN ? ELSE name_en END,'
            .' address_en = CASE WHEN CAST(? AS boolean) THEN ? ELSE address_en END'
            .' WHERE source_id = ? AND source_version < ?',
            [
                $content->sourceVersion, $content->name, $content->cityCode,
                $content->address, $content->timezone,
                $content->nameEnProvided ? 'true' : 'false', $content->nameEn,
                $content->addressEnProvided ? 'true' : 'false', $content->addressEn, $content->sourceId,
                $content->sourceVersion,
            ],
        );
        $this->entityManager->refresh($existing);

        return $existing;
    }

    private function applySharedSpeaker(SpeakerContent $content): Speaker
    {
        $existing = $this->entityManager->find(Speaker::class, $content->sourceId);
        if (null === $existing) {
            // Concurrent creation of the same ID is resolved by the batch retry:
            // the loser sees a unique violation, rolls back and re-reads the row.
            $existing = new Speaker($content);
            $this->entityManager->persist($existing);

            return $existing;
        }
        if ($content->sourceVersion <= $existing->getSourceVersion()) {
            // A delayed snapshot never overwrites fresher stored data.
            return $existing;
        }

        // Atomic compare-and-update by ID: the version guard lives in the SQL,
        // so a concurrent import that commits a newer version in between makes
        // this statement a no-op instead of a lost update.
        if ($this->entityManager->getUnitOfWork()->isScheduledForInsert($existing)) {
            $existing->updateContent($content);

            return $existing;
        }

        $this->entityManager->getConnection()->executeStatement(
            'UPDATE speaker SET source_version = ?, name = ?, bio_ru = ?, bio_en = ?, photo_url = ?,'
            .' name_en = CASE WHEN CAST(? AS boolean) THEN ? ELSE name_en END'
            .' WHERE source_id = ? AND source_version < ?',
            [
                $content->sourceVersion, $content->name, $content->bioRu,
                $content->bioEn, $content->photoUrl,
                $content->nameEnProvided ? 'true' : 'false', $content->nameEn, $content->sourceId,
                $content->sourceVersion,
            ],
        );
        $this->entityManager->refresh($existing);

        return $existing;
    }

    /** @param array<string, array{title: ?string, description: ?string, programme: ?string}> $translations */
    private function buildTranslations(array $translations, array $previous): array
    {
        $result = [];
        foreach ($translations as $locale => $texts) {
            $result[$locale] = new EventTranslationContent(
                locale: $locale,
                title: $texts['title'],
                description: array_key_exists('body', $texts) ? $texts['body'] : $texts['description'],
                programme: $texts['programme'],
                summary: array_key_exists('body', $texts) ? $texts['description'] : ($previous[$locale]->summary ?? null),
            );
        }
        foreach ($previous as $locale => $texts) {
            if (!isset($result[$locale]) && $texts->summary !== null) {
                $result[$locale] = new EventTranslationContent($locale, null, null, null, $texts->summary);
            }
        }

        return $result;
    }
}
