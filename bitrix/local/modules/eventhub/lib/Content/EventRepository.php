<?php

declare(strict_types=1);

namespace EventHub\Content;

use Bitrix\Main\Application;

/**
 * Builds full versioned event snapshots for the protected export.
 *
 * Versions are monotonic per source element ID and are stored in
 * b_eventhub_content_version. An unchanged snapshot keeps its version, so a
 * repeated export is stable. Event versions also cover related speakers and
 * venues: editing a shared object changes that object's version, which in
 * turn revises every event that references it, without re-saving the event.
 *
 * The whole read-and-bump cycle runs under a MySQL advisory lock so parallel
 * exports always pair consistent content with a consistent version.
 */
final class EventRepository
{
    private const EVENTS_XML_ID = 'eventhub-events';
    private const SPEAKERS_XML_ID = 'eventhub-speakers';
    private const VENUES_XML_ID = 'eventhub-venues';
    private const VERSION_TABLE = 'b_eventhub_content_version';
    private const EXPORT_LOCK = 'eventhub.export';

    /** @return list<array<string, mixed>> */
    public function export(?string $id = null): array
    {
        if ($id !== null && !ctype_digit($id)) {
            throw new \InvalidArgumentException('invalid_id');
        }

        $connection = Application::getConnection();
        // The lock name is a compile-time constant; no user input is interpolated.
        $lockRow = $connection->query("SELECT GET_LOCK('".self::EXPORT_LOCK."', 30) AS LOCKED")->fetch();
        if ((int) ($lockRow['LOCKED'] ?? 0) !== 1) {
            throw new \RuntimeException('Another export holds the version lock');
        }

        try {
            $connection->startTransaction();
            $items = $this->buildSnapshots($id);
            $connection->commitTransaction();

            return $items;
        } catch (\Throwable $exception) {
            $connection->rollbackTransaction();
            throw $exception;
        } finally {
            $connection->query("SELECT RELEASE_LOCK('".self::EXPORT_LOCK."')");
        }
    }

    /** @return list<array<string, mixed>> */
    private function buildSnapshots(?string $id): array
    {
        $eventsBlock = $this->blockId(self::EVENTS_XML_ID);
        $speakersBlock = $this->blockId(self::SPEAKERS_XML_ID);
        $venuesBlock = $this->blockId(self::VENUES_XML_ID);

        $events = $this->loadElements($eventsBlock, $id === null ? [] : ['ID' => (int) $id]);
        if ($id !== null && !isset($events[(int) $id])) {
            return [];
        }

        $speakerIds = [];
        $venueIds = [];
        foreach ($events as $entry) {
            foreach ($this->linkedElementIds($entry['properties']['SPEAKERS'] ?? null) as $linkedId) {
                $speakerIds[$linkedId] = true;
            }
            foreach ($this->linkedElementIds($entry['properties']['VENUE'] ?? null) as $linkedId) {
                $venueIds[$linkedId] = true;
            }
        }

        // Shared objects are versioned before the events that reference them.
        $speakers = $speakerIds === [] ? [] : $this->loadElements($speakersBlock, ['ID' => array_keys($speakerIds)]);
        $venues = $venueIds === [] ? [] : $this->loadElements($venuesBlock, ['ID' => array_keys($venueIds)]);

        $enumCodes = $this->enumCodes($events, $venues);

        $speakerContents = [];
        foreach ($speakers as $elementId => $entry) {
            $properties = $entry['properties'];
            $photoUrl = (string) ($properties['PHOTO_URL']['VALUE'] ?? '');
            $content = [
                'sourceId' => (string) $elementId,
                'name' => $entry['fields']['~NAME'],
                'nameEn' => ContentTexts::english($properties, 'NAME_EN'),
                'bioRu' => ContentTexts::fromStorage($properties['BIO_RU'] ?? null),
                'bioEn' => ContentTexts::english($properties, 'BIO_EN'),
                'photoUrl' => $photoUrl === '' ? null : $photoUrl,
            ];
            ContentTexts::validate($content['name'], 255, 'Speaker '.$elementId.'.name', true);
            ContentTexts::validate($content['bioRu'], 65535, 'Speaker '.$elementId.'.bioRu');
            $hash = hash('sha256', json_encode($content, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
            $content['sourceVersion'] = $this->versionFor($elementId, $hash);
            $speakerContents[$elementId] = $content;
        }

        $venueContents = [];
        foreach ($venues as $elementId => $entry) {
            $properties = $entry['properties'];
            $address = ContentTexts::fromStorage($properties['ADDRESS'] ?? null);
            $timezone = (string) ($properties['TIMEZONE']['VALUE'] ?? '');
            $content = [
                'sourceId' => (string) $elementId,
                'name' => $entry['fields']['~NAME'],
                'nameEn' => ContentTexts::english($properties, 'NAME_EN'),
                'cityCode' => $this->enumCode($properties['CITY_CODE'] ?? null, $enumCodes),
                'address' => $address,
                'addressEn' => ContentTexts::english($properties, 'ADDRESS_EN'),
                'timezone' => $timezone === '' ? null : $timezone,
            ];
            ContentTexts::validate($content['name'], 255, 'Venue '.$elementId.'.name', true);
            ContentTexts::validate($content['address'], 1000, 'Venue '.$elementId.'.address');
            $hash = hash('sha256', json_encode($content, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
            $content['sourceVersion'] = $this->versionFor($elementId, $hash);
            $venueContents[$elementId] = $content;
        }

        $items = [];
        foreach ($events as $elementId => $entry) {
            $fields = $entry['fields'];
            $properties = $entry['properties'];
            $priceAmountMinor = $this->integerValue($properties['PRICE_AMOUNT_MINOR'] ?? null);
            $priceCurrency = strtoupper(trim((string) ($properties['PRICE_CURRENCY']['VALUE'] ?? '')));
            if ($priceAmountMinor !== null && ($priceCurrency === '' || preg_match('/^(?:руб\.?|₽)$/iu', $priceCurrency))) {
                $priceCurrency = 'RUB';
            }
            $registrationOpensAt = (string) ($properties['REGISTRATION_OPENS_AT']['VALUE'] ?? '');
            $coverImageUrl = (string) ($properties['COVER_IMAGE_URL']['VALUE'] ?? '');
            $programmeRu = (string) ($properties['PROGRAM_RU']['VALUE'] ?? '');
            $programmeEn = (string) ($properties['PROGRAM_EN']['VALUE'] ?? '');

            $venueContent = null;
            foreach ($this->linkedElementIds($properties['VENUE'] ?? null) as $linkedId) {
                if (isset($venueContents[$linkedId])) {
                    $venueContent = $venueContents[$linkedId];
                }
                // A vanished link is skipped, not an export failure.
            }

            $speakersOut = [];
            $position = 0;
            foreach ($this->linkedElementIds($properties['SPEAKERS'] ?? null) as $linkedId) {
                if (!isset($speakerContents[$linkedId])) {
                    continue;
                }
                $speakersOut[] = array_merge(['position' => $position], $speakerContents[$linkedId]);
                ++$position;
            }

            $item = [
                'sourceId' => (string) $elementId,
                'published' => $fields['ACTIVE'] === 'Y',
                'startsAt' => (string) ($properties['STARTS_AT']['VALUE'] ?? ''),
                'endsAt' => EventTiming::validate(
                    $properties['STARTS_AT']['VALUE'] ?? null,
                    $properties['ENDS_AT']['VALUE'] ?? null,
                ),
                'timezone' => (string) ($properties['TIMEZONE']['VALUE'] ?? ''),
                'capacity' => $this->integerValue($properties['CAPACITY'] ?? null),
                'format' => $this->enumCode($properties['FORMAT'] ?? null, $enumCodes),
                'cityCode' => $this->enumCode($properties['CITY_CODE'] ?? null, $enumCodes),
                'topicCode' => $this->enumCode($properties['TOPIC_CODE'] ?? null, $enumCodes),
                'priceAmountMinor' => $priceAmountMinor,
                'priceCurrency' => $priceAmountMinor === null ? null : $priceCurrency,
                'registrationOpensAt' => $registrationOpensAt === '' ? null : $registrationOpensAt,
                'organizerId' => $this->integerValue($properties['ORGANIZER_ID'] ?? null) !== null
                    ? (string) $this->integerValue($properties['ORGANIZER_ID'] ?? null)
                    : null,
                'coverImageUrl' => $coverImageUrl === '' ? null : $coverImageUrl,
                'venue' => $venueContent,
                'speakers' => $speakersOut,
                'programmeItems' => $this->programmeItems($properties['PROGRAMME_ITEMS'] ?? null, $elementId),
                'translations' => [
                    'ru' => [
                        'title' => $fields['~NAME'],
                        'description' => ContentTexts::validate((string) ($fields['~PREVIEW_TEXT'] ?? ''), 500, 'Event '.$elementId.'.description'),
                        'body' => ContentTexts::validate((string) ($fields['~DETAIL_TEXT'] ?? ''), 65535, 'Event '.$elementId.'.body'),
                        'programme' => $programmeRu === '' ? null : $programmeRu,
                    ],
                    'en' => [
                        'title' => ContentTexts::english($properties, 'TITLE_EN'),
                        'description' => ContentTexts::english($properties, 'PREVIEW_TEXT_EN'),
                        'body' => ContentTexts::english($properties, 'DESCRIPTION_EN'),
                        'programme' => $programmeEn === '' ? null : $programmeEn,
                    ],
                ],
            ];
            ContentTexts::validate($fields['~NAME'], 255, 'Event '.$elementId.'.title', true);

            // The event hash covers its own fields plus the versions of the
            // related objects, so a shared-object edit revises every linked event.
            $hashSource = $item;
            $hashSource['venue'] = $venueContent === null ? null : [$venueContent['sourceId'], $venueContent['sourceVersion']];
            $hashSource['speakers'] = array_map(
                static fn (array $speaker): array => [$speaker['sourceId'], $speaker['sourceVersion']],
                $speakersOut,
            );
            $item['sourceVersion'] = $this->versionFor($elementId, hash('sha256', json_encode($hashSource, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)));

            $items[] = $item;
        }

        return $items;
    }

    /** Load elements keyed by ID with their fields and properties keyed by property CODE. @return array<int, array{fields: array<string, mixed>, properties: array<string, mixed>}> */
    private function loadElements(int $blockId, array $filter): array
    {
        $filter['IBLOCK_ID'] = $blockId;
        $result = \CIBlockElement::GetList(['ID' => 'ASC'], $filter, false, false,
            ['ID', 'IBLOCK_ID', 'NAME', '~NAME', 'PREVIEW_TEXT', '~PREVIEW_TEXT', 'DETAIL_TEXT', '~DETAIL_TEXT', 'ACTIVE']);
        $elements = [];
        $ids = [];
        while ($element = $result->GetNextElement()) {
            $fields = $element->GetFields();
            $id = (int) $fields['ID'];
            $ids[] = $id;
            $elements[$id] = ['fields' => $fields, 'properties' => []];
        }

        // Property values are read from b_iblock_element_property: the element
        // API of this core version does not return them via GetProperties().
        if ($ids !== []) {
            $rowsByElement = $this->elementPropertyRows($ids);
            $codes = $this->propertyCodes($blockId);
            foreach ($elements as $id => &$entry) {
                foreach ($rowsByElement[$id] ?? [] as $propertyId => $rows) {
                    if (!isset($codes[$propertyId])) {
                        continue;
                    }
                    $info = $codes[$propertyId];
                    if ($info['multiple'] || count($rows) > 1) {
                        $entry['properties'][$info['code']] = array_map(
                            static fn (array $row): array => ['VALUE' => $row['value'], 'DESCRIPTION' => $row['description'], 'IBLOCK_PROPERTY_ID' => $propertyId],
                            $rows,
                        );
                    } else {
                        $row = $rows[0];
                        // LIST properties may carry the enum ID in VALUE_ENUM only.
                        $value = $info['type'] === 'L' && !preg_match('/^\d+$/', (string) $row['value'])
                            ? (string) $row['enum']
                            : (string) $row['value'];
                        $entry['properties'][$info['code']] = ['VALUE' => $value, 'IBLOCK_PROPERTY_ID' => $propertyId];
                    }
                }
            }
            unset($entry);
        }

        return $elements;
    }

    /** @return array<int, array<int, list<array{value: string, enum: int, description: string}>>> */
    private function elementPropertyRows(array $elementIds): array
    {
        // All interpolated values are integers produced by the caller.
        $connection = Application::getConnection();
        $result = $connection->query(
            'SELECT IBLOCK_ELEMENT_ID, IBLOCK_PROPERTY_ID, VALUE, VALUE_ENUM, DESCRIPTION FROM b_iblock_element_property'
            .' WHERE IBLOCK_ELEMENT_ID IN ('.implode(',', array_map('intval', $elementIds)).') ORDER BY ID',
        );
        $rows = [];
        while ($row = $result->fetch()) {
            $rows[(int) $row['IBLOCK_ELEMENT_ID']][(int) $row['IBLOCK_PROPERTY_ID']][] = [
                'value' => (string) $row['VALUE'],
                'enum' => (int) $row['VALUE_ENUM'],
                'description' => (string) $row['DESCRIPTION'],
            ];
        }

        return $rows;
    }

    /** @return array<int, array{code: string, multiple: bool, type: string}> */
    private function propertyCodes(int $blockId): array
    {
        $codes = [];
        $result = \CIBlockProperty::GetList([], ['IBLOCK_ID' => $blockId]);
        while ($row = $result->Fetch()) {
            $codes[(int) $row['ID']] = [
                'code' => (string) $row['CODE'],
                'multiple' => $row['MULTIPLE'] === 'Y',
                'type' => (string) $row['PROPERTY_TYPE'],
            ];
        }

        return $codes;
    }

    /** @return list<int> Linked element IDs in stable property-value order. */
    private function linkedElementIds(mixed $property): array
    {
        if ($property === null || $property === []) {
            return [];
        }
        // Single E properties are flat rows; multiple E properties are lists of rows.
        if (is_array($property) && isset($property['VALUE']) && !isset($property[0])) {
            $property = [$property];
        }
        if (!is_array($property)) {
            return [];
        }
        $rows = array_values(array_filter($property, static fn ($row): bool => is_array($row) && isset($row['VALUE'])));
        usort($rows, static fn (array $a, array $b): int => ((int) ($a['VALUE_ID'] ?? 0)) <=> ((int) ($b['VALUE_ID'] ?? 0)));

        $ids = [];
        foreach ($rows as $row) {
            if (preg_match('/^\d+$/', (string) $row['VALUE'])) {
                $ids[] = (int) $row['VALUE'];
            }
        }

        return $ids;
    }

    /** Resolve list property values to their enum XML_ID codes. @return array<int, string> */
    private function enumCodes(array $events, array $venues): array
    {
        $byProperty = [];
        foreach (array_merge($events, $venues) as $entry) {
            foreach (['FORMAT', 'CITY_CODE', 'TOPIC_CODE'] as $code) {
                $property = $entry['properties'][$code] ?? null;
                if (!is_array($property)) {
                    continue;
                }
                $rows = isset($property[0]) ? $property : [$property];
                foreach ($rows as $row) {
                    if (is_array($row) && preg_match('/^\d+$/', (string) ($row['VALUE'] ?? ''))) {
                        $byProperty[(int) $row['IBLOCK_PROPERTY_ID']][(int) $row['VALUE']] = true;
                    }
                }
            }
        }
        if ($byProperty === []) {
            return [];
        }

        // All interpolated values are integers produced above.
        $connection = Application::getConnection();
        $codes = [];
        foreach ($byProperty as $propertyId => $valueIds) {
            $result = $connection->query(
                'SELECT ID, XML_ID FROM b_iblock_property_enum WHERE PROPERTY_ID = '.$propertyId
                .' AND ID IN ('.implode(',', array_map('intval', array_keys($valueIds))).')',
            );
            while ($row = $result->fetch()) {
                $codes[(int) $row['ID']] = (string) $row['XML_ID'];
            }
        }

        return $codes;
    }

    private function enumCode(mixed $property, array $enumCodes): string
    {
        if (!is_array($property)) {
            return '';
        }
        $rows = isset($property[0]) ? $property : [$property];
        foreach ($rows as $row) {
            if (is_array($row) && preg_match('/^\d+$/', (string) ($row['VALUE'] ?? ''))) {
                return $enumCodes[(int) $row['VALUE']] ?? '';
            }
        }

        return '';
    }

    /** Bump the element version when its content hash changed; keep it otherwise. */
    private function versionFor(int $elementId, string $hash): int
    {
        $connection = Application::getConnection();
        // The hash is a SHA-256 hex digest and the ID an integer: safe to inline.
        $row = $connection->query(
            'SELECT CONTENT_HASH, CONTENT_VERSION FROM '.self::VERSION_TABLE.' WHERE ELEMENT_ID = '.$elementId,
        )->fetch();

        if ($row !== false && hash_equals((string) $row['CONTENT_HASH'], $hash)) {
            return (int) $row['CONTENT_VERSION'];
        }

        $version = $row === false ? 1 : (int) $row['CONTENT_VERSION'] + 1;
        $now = date('Y-m-d H:i:s');
        if ($row === false) {
            $connection->query(
                'INSERT INTO '.self::VERSION_TABLE.' (ELEMENT_ID, CONTENT_HASH, CONTENT_VERSION, UPDATED_AT)'
                ." VALUES ({$elementId}, '{$hash}', {$version}, '{$now}')",
            );
        } else {
            $connection->query(
                'UPDATE '.self::VERSION_TABLE." SET CONTENT_HASH = '{$hash}', CONTENT_VERSION = {$version}, UPDATED_AT = '{$now}'"
                .' WHERE ELEMENT_ID = '.$elementId,
            );
        }

        return $version;
    }

    private function integerValue(mixed $property): ?int
    {
        if (!is_array($property)) {
            return null;
        }
        $rows = isset($property[0]) ? $property : [$property];
        foreach ($rows as $row) {
            if (is_array($row) && preg_match('/^-?\d+$/', (string) ($row['VALUE'] ?? ''))) {
                return (int) $row['VALUE'];
            }
        }

        return null;
    }

    private function programmeItems(?array $property, int $elementId): ?array
    {
        try {
            return ProgrammeItems::fromStorage(
                $property === null ? [] : (array_key_exists('VALUE', $property) ? [$property] : $property),
            );
        } catch (\UnexpectedValueException $exception) {
            throw new \UnexpectedValueException('Event '.$elementId.': '.$exception->getMessage(), 0, $exception);
        }
    }

    private function blockId(string $xmlId): int
    {
        $block = \CIBlock::GetList([], ['XML_ID' => $xmlId])->Fetch();
        if (!$block) {
            throw new \RuntimeException('content_not_initialized');
        }

        return (int) $block['ID'];
    }
}
