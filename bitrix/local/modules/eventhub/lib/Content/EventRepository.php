<?php

declare(strict_types=1);

namespace EventHub\Content;

final class EventRepository
{
    public function published(?string $id = null): array
    {
        $block = \CIBlock::GetList([], ['XML_ID' => 'eventhub-events'])->Fetch();
        if (!$block) {
            throw new \RuntimeException('content_not_initialized');
        }
        $filter = ['IBLOCK_ID' => $block['ID'], 'ACTIVE' => 'Y'];
        if ($id !== null) {
            if (!ctype_digit($id)) {
                throw new \InvalidArgumentException('invalid_id');
            }
            $filter['ID'] = (int) $id;
        }
        $result = \CIBlockElement::GetList(['ID' => 'ASC'], $filter, false, false,
            ['ID', 'IBLOCK_ID', 'NAME', 'DETAIL_TEXT']);
        $items = [];
        while ($element = $result->GetNextElement()) {
            $fields = $element->GetFields();
            $properties = $element->GetProperties();
            $items[] = [
                'sourceId' => (string) $fields['ID'], 'title' => $fields['~NAME'],
                'description' => $fields['~DETAIL_TEXT'] ?? '',
                'startsAt' => (string) ($properties['STARTS_AT']['VALUE'] ?? ''),
                'timezone' => (string) ($properties['TIMEZONE']['VALUE'] ?? ''),
                'capacity' => isset($properties['CAPACITY']['VALUE']) && preg_match('/^-?\d+$/', (string) $properties['CAPACITY']['VALUE'])
                    ? (int) $properties['CAPACITY']['VALUE'] : null,
            ];
        }
        return $items;
    }
}
