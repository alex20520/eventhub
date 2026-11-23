<?php

declare(strict_types=1);

namespace EventHub\EventHandler;

use EventHub\Delivery\ContentOutbox;

final class EventUpdateHandler
{
    private const EVENTS_XML_ID = 'eventhub-events';
    private const SPEAKERS_XML_ID = 'eventhub-speakers';
    private const VENUES_XML_ID = 'eventhub-venues';

    public static function onAfterAdd(array $fields): void
    {
        self::enqueue(
            (int) ($fields['RESULT'] ?? 0),
            (int) ($fields['IBLOCK_ID'] ?? 0),
        );
    }

    public static function onAfterUpdate(array $fields): void
    {
        if (($fields['RESULT'] ?? false) !== true) {
            return;
        }

        self::enqueueUpdatedElement(
            (int) ($fields['ID'] ?? 0),
            (int) ($fields['IBLOCK_ID'] ?? 0),
        );
    }

    public static function onAfterPropertyUpdate(int $elementId, int $blockId): void
    {
        if (\CIBlockElement::GetIBlockByID($elementId) !== $blockId) {
            return;
        }

        self::enqueueUpdatedElement($elementId, $blockId);
    }

    private static function enqueueUpdatedElement(int $elementId, int $blockId): void
    {
        $xmlId = self::getBlockXmlId($blockId);
        $propertyCode = match ($xmlId) {
            self::SPEAKERS_XML_ID => 'SPEAKERS',
            self::VENUES_XML_ID => 'VENUE',
            default => null,
        };
        if ($propertyCode !== null) {
            self::enqueueRelatedEvents($elementId, $propertyCode);

            return;
        }

        if ($xmlId === self::EVENTS_XML_ID && $elementId > 0) {
            (new ContentOutbox())->enqueue((string) $elementId);
        }
    }

    private static function getBlockXmlId(int $blockId): string
    {
        if ($blockId <= 0) {
            return '';
        }

        $block = \CIBlock::GetList([], [
            'ID' => $blockId,
        ])->Fetch();

        return $block ? (string) ($block['XML_ID'] ?? '') : '';
    }

    private static function enqueueRelatedEvents(int $relatedElementId, string $propertyCode): void
    {
        if ($relatedElementId <= 0) {
            return;
        }

        $eventsBlock = \CIBlock::GetList([], [
            'XML_ID' => self::EVENTS_XML_ID,
        ])->Fetch();
        if (!$eventsBlock) {
            return;
        }

        $result = \CIBlockElement::GetList(
            ['ID' => 'ASC'],
            [
                'IBLOCK_ID' => (int) $eventsBlock['ID'],
                'PROPERTY_'.$propertyCode => $relatedElementId,
                'CHECK_PERMISSIONS' => 'N',
            ],
            false,
            false,
            ['ID'],
        );

        $eventIds = [];
        while ($event = $result->Fetch()) {
            $eventId = (int) $event['ID'];
            if ($eventId > 0) {
                $eventIds[$eventId] = $eventId;
            }
        }

        (new ContentOutbox())->enqueueMany(
            array_map(static fn (int $eventId): string => (string) $eventId, array_values($eventIds)),
        );
    }

    private static function enqueue(int $elementId, int $blockId): void
    {
        if ($elementId <= 0 || $blockId <= 0) {
            return;
        }

        $block = \CIBlock::GetList([], [
            'ID' => $blockId,
            'XML_ID' => self::EVENTS_XML_ID,
        ])->Fetch();
        if (!$block) {
            return;
        }

        (new ContentOutbox())->enqueue((string) $elementId);
    }
}
