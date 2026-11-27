<?php

declare(strict_types=1);

namespace EventHub\Content;

final class EventTiming
{
    public static function validate(mixed $start, mixed $end): ?string
    {
        if (!ProgrammeItems::validDateTime($start)) {
            throw new \UnexpectedValueException('STARTS_AT: expected RFC3339 with offset and whole seconds');
        }
        if ($end === null || $end === '') {
            return null;
        }
        if (!ProgrammeItems::validDateTime($end)) {
            throw new \UnexpectedValueException('ENDS_AT: expected RFC3339 with offset and whole seconds or an empty value');
        }
        if (new \DateTimeImmutable($end) <= new \DateTimeImmutable($start)) {
            throw new \UnexpectedValueException('ENDS_AT: must be after STARTS_AT');
        }

        return $end;
    }

    public static function beforeSave(array &$fields): bool
    {
        $id = (int) ($fields['ID'] ?? 0);
        $blockId = (int) ($fields['IBLOCK_ID'] ?? ($id > 0 ? \CIBlockElement::GetIBlockByID($id) : 0));
        $block = \CIBlock::GetList([], ['ID' => $blockId, 'XML_ID' => 'eventhub-events'])->Fetch();
        if (!$block) {
            return true;
        }
        try {
            $values = [];
            foreach (['STARTS_AT', 'ENDS_AT'] as $code) {
                $property = \CIBlockProperty::GetList([], ['IBLOCK_ID' => $blockId, 'CODE' => $code])->Fetch();
                $submitted = $fields['PROPERTY_VALUES'] ?? [];
                if (array_key_exists($code, $submitted) || ($property && array_key_exists($property['ID'], $submitted))) {
                    $raw = $submitted[$code] ?? $submitted[$property['ID']];
                    $values[$code] = self::scalarValue($raw);
                } else {
                    $stored = $id > 0 ? \CIBlockElement::GetProperty($blockId, $id, [], ['CODE' => $code])->Fetch() : false;
                    $values[$code] = $stored ? $stored['VALUE'] : null;
                }
            }
            self::validate($values['STARTS_AT'], $values['ENDS_AT']);
        } catch (\UnexpectedValueException $exception) {
            global $APPLICATION;
            $APPLICATION->ThrowException($exception->getMessage());

            return false;
        }

        return true;
    }

    private static function scalarValue(mixed $value): mixed
    {
        if (!is_array($value)) {
            return $value;
        }
        if (array_key_exists('VALUE', $value)) {
            return $value['VALUE'];
        }
        if (count($value) === 1) {
            $first = reset($value);

            return is_array($first) && array_key_exists('VALUE', $first) ? $first['VALUE'] : $first;
        }

        return $value;
    }
}
