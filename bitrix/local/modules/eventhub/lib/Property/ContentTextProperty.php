<?php

declare(strict_types=1);

namespace EventHub\Property;

use EventHub\Content\ContentTexts;

final class ContentTextProperty
{
    public static function description(): array
    {
        return [
            'PROPERTY_TYPE' => 'S', 'USER_TYPE' => 'EventHubText', 'DESCRIPTION' => 'EventHub: текст',
            'GetPropertyFieldHtml' => [self::class, 'render'],
            'CheckFields' => [self::class, 'checkFields'],
        ];
    }

    public static function longDescription(): array
    {
        return [
            'PROPERTY_TYPE' => 'S', 'USER_TYPE' => 'EventHubLongText', 'DESCRIPTION' => 'EventHub: подробный текст',
            'GetPropertyFieldHtml' => [self::class, 'render'],
            'GetPropertyFieldHtmlMulty' => [self::class, 'renderMultiple'],
            'CheckFields' => [self::class, 'checkFields'],
            'ConvertToDB' => [self::class, 'convertToDb'],
        ];
    }

    public static function inheritDescription(): array
    {
        return [
            'PROPERTY_TYPE' => 'S', 'USER_TYPE' => 'EventHubInherit', 'DESCRIPTION' => 'EventHub: наследование RU',
            'GetPropertyFieldHtml' => [self::class, 'renderInherit'],
            'CheckFields' => [self::class, 'checkInherit'],
        ];
    }

    public static function checkFields(array $property, array $value): array
    {
        try {
            $raw = $value['VALUE'] ?? null;
            $code = (string) ($property['CODE'] ?? 'text');
            ContentTexts::validate(is_array($raw) ? ($raw['chunk'] ?? $raw) : $raw, ContentTexts::limit($code), $code);

            return [];
        } catch (\UnexpectedValueException $exception) {
            return [$exception->getMessage()];
        }
    }

    public static function checkInherit(array $property, array $value): array
    {
        return in_array($value['VALUE'] ?? null, ['Y', 'N'], true) ? [] : [$property['CODE'].': expected Y or N'];
    }

    public static function convertToDb(array $property, array $value): array
    {
        if ($value['DEFAULT_VALUE'] ?? false) {
            $value['VALUE'] = '';

            return $value;
        }
        $raw = $value['VALUE'] ?? null;
        $text = $raw;
        if (str_starts_with($value['DESCRIPTION'] ?? '', 'text:')) {
            try {
                $text = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
            } catch (\JsonException $exception) {
                throw new \UnexpectedValueException($property['CODE'].': invalid storage chunk', 0, $exception);
            }
        }
        ContentTexts::validate($text, 65535, $property['CODE']);
        $value['VALUE'] = json_encode($text ?? '', JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        if (strlen($value['VALUE']) > 65535) {
            throw new \UnexpectedValueException($property['CODE'].': use ContentTexts::storageValues for long programmatic writes');
        }
        $value['DESCRIPTION'] = $value['DESCRIPTION'] ?? 'text:0';
        if ($value['DESCRIPTION'] === '') {
            $value['DESCRIPTION'] = 'text:0';
        }

        return $value;
    }

    public static function beforeSave(array &$fields): bool
    {
        $id = (int) ($fields['ID'] ?? 0);
        $blockId = (int) ($fields['IBLOCK_ID'] ?? ($id > 0 ? \CIBlockElement::GetIBlockByID($id) : 0));
        $block = \CIBlock::GetList([], ['ID' => $blockId])->Fetch();
        if (!$block || !in_array($block['XML_ID'], ['eventhub-events', 'eventhub-speakers', 'eventhub-venues'], true)) {
            return true;
        }
        try {
            foreach (['NAME' => 255, 'PREVIEW_TEXT' => 500, 'DETAIL_TEXT' => 65535] as $field => $limit) {
                if (array_key_exists($field, $fields)) {
                    ContentTexts::validate($fields[$field], $limit, $field, $field === 'NAME');
                }
            }
            if (!is_array($fields['PROPERTY_VALUES'] ?? null)) {
                return true;
            }
            $properties = \CIBlockProperty::GetList([], ['IBLOCK_ID' => $blockId, 'USER_TYPE' => 'EventHubLongText']);
            while ($property = $properties->Fetch()) {
                if ($property['USER_TYPE'] !== 'EventHubLongText') {
                    continue;
                }
                foreach ([$property['ID'], $property['CODE']] as $key) {
                    if (!array_key_exists($key, $fields['PROPERTY_VALUES'])) {
                        continue;
                    }
                    $values = $fields['PROPERTY_VALUES'][$key];
                    if (!is_array($values)) {
                        $raw = $values;
                    } elseif (array_key_exists('VALUE', $values)) {
                        $raw = $values['VALUE'];
                    } else {
                        $first = reset($values);
                        if (is_array($first) && str_starts_with($first['DESCRIPTION'] ?? '', 'text:')) {
                            $raw = ContentTexts::fromStorage($values);
                        } elseif (count($values) <= 1) {
                            $raw = is_array($first) ? ($first['VALUE'] ?? null) : $first;
                        } else {
                            throw new \UnexpectedValueException($property['CODE'].': expected one text editor');
                        }
                    }
                    ContentTexts::validate($raw, 65535, $property['CODE']);
                    $fields['PROPERTY_VALUES'][$key] = ContentTexts::storageValues($raw ?? '');
                }
            }
        } catch (\UnexpectedValueException $exception) {
            global $APPLICATION;
            $APPLICATION->ThrowException($exception->getMessage());

            return false;
        }

        return true;
    }

    public static function render(array $property, array $value, array $control): string
    {
        $raw = $value['VALUE'] ?? '';
        $text = is_string($raw) ? $raw : '';

        return '<textarea rows="'.(ContentTexts::limit($property['CODE']) > 1000 ? '8' : '2').'" cols="70" name="'.self::escape($control['VALUE']).'">'.self::escape($text).'</textarea>';
    }

    public static function renderMultiple(array $property, array $values, array $control): string
    {
        try {
            $first = reset($values);
            $text = $first && str_starts_with($first['DESCRIPTION'] ?? '', 'text:')
                ? ContentTexts::fromStorage($values)
                : (is_array($first) ? ($first['VALUE'] ?? '') : '');
            ContentTexts::validate($text, 65535, $property['CODE']);
        } catch (\UnexpectedValueException $exception) {
            return '<strong role="alert">'.self::escape($property['CODE'].': '.$exception->getMessage()).'</strong>'
                .'<input type="hidden" name="'.self::escape($control['VALUE'].'[n0][VALUE][invalid]').'" value="1">';
        }
        $control['VALUE'] .= '[n0][VALUE]';

        return self::render($property, ['VALUE' => $text ?? ''], $control);
    }

    public static function renderInherit(array $property, array $value, array $control): string
    {
        $name = self::escape($control['VALUE']);

        return '<select name="'.$name.'"><option value="Y"'.(($value['VALUE'] ?? 'Y') !== 'N' ? ' selected' : '').'>Наследовать RU</option>'
            .'<option value="N"'.(($value['VALUE'] ?? 'Y') === 'N' ? ' selected' : '').'>Собственное значение</option></select>';
    }

    private static function escape(string $text): string
    {
        return htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
