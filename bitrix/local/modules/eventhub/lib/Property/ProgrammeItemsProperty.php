<?php

declare(strict_types=1);

namespace EventHub\Property;

use EventHub\Content\ProgrammeItems;

/** One structured editor backed by native multiple string values. */
final class ProgrammeItemsProperty
{
    public static function description(): array
    {
        return [
            'PROPERTY_TYPE' => 'S',
            'USER_TYPE' => 'EventHubProgramme',
            'DESCRIPTION' => 'EventHub: программа мероприятия',
            'GetPropertyFieldHtml' => [self::class, 'render'],
            'GetPropertyFieldHtmlMulty' => [self::class, 'renderMultiple'],
            'CheckFields' => [self::class, 'checkFields'],
            'ConvertToDB' => [self::class, 'convertToDb'],
        ];
    }

    public static function checkFields(array $property, array $value): array
    {
        try {
            self::read($value['VALUE'] ?? null);

            return [];
        } catch (\UnexpectedValueException $exception) {
            return [$exception->getMessage()];
        }
    }

    public static function convertToDb(array $property, array $value): array
    {
        $value['VALUE'] = ProgrammeItems::encode(self::read($value['VALUE'] ?? null));
        if (strlen($value['VALUE']) > 65535) {
            throw new \UnexpectedValueException('PROGRAMME_ITEMS: use ProgrammeItems::storageValues for multiple items');
        }

        return $value;
    }

    public static function beforeSave(array &$fields): bool
    {
        if (!is_array($fields['PROPERTY_VALUES'] ?? null)) {
            return true;
        }
        $blockId = (int) ($fields['IBLOCK_ID'] ?? 0);
        if ($blockId === 0 && !empty($fields['ID'])) {
            $blockId = (int) \CIBlockElement::GetIBlockByID((int) $fields['ID']);
        }
        $property = \CIBlockProperty::GetList([], [
            'IBLOCK_ID' => $blockId, 'CODE' => 'PROGRAMME_ITEMS', 'USER_TYPE' => 'EventHubProgramme',
        ])->Fetch();
        if (!$property) {
            return true;
        }
        foreach ([$property['ID'], 'PROGRAMME_ITEMS'] as $key) {
            if (!array_key_exists($key, $fields['PROPERTY_VALUES'])) {
                continue;
            }
            try {
                $values = $fields['PROPERTY_VALUES'][$key];
                if (!is_array($values)) {
                    $values = [['VALUE' => $values]];
                } elseif (array_key_exists('VALUE', $values)) {
                    $values = [$values];
                }
                $first = reset($values);
                $raw = is_array($first) ? ($first['VALUE'] ?? null) : $first;
                $items = is_array($raw) && isset($raw['state'])
                    ? self::read($raw) : ProgrammeItems::fromStorage($values);
                $fields['PROPERTY_VALUES'][$key] = ProgrammeItems::storageValues($items);
            } catch (\UnexpectedValueException $exception) {
                global $APPLICATION;
                $APPLICATION->ThrowException($exception->getMessage());

                return false;
            }
        }

        return true;
    }

    public static function renderMultiple(array $property, array $values, array $control): string
    {
        $first = reset($values);
        $raw = is_array($first) ? ($first['VALUE'] ?? null) : $first;
        if (is_array($raw) && isset($raw['state'])) {
            $value = $raw;
        } else {
            try {
                $value = ProgrammeItems::encode(ProgrammeItems::fromStorage($values));
            } catch (\UnexpectedValueException $exception) {
                return '<strong role="alert">'.self::escape($exception->getMessage()).'</strong>'
                    .'<input type="hidden" name="'.self::escape($control['VALUE'].'[n0][VALUE]').'" value="{">';
            }
        }
        $control['VALUE'] .= '[n0][VALUE]';

        return self::render($property, ['VALUE' => $value], $control);
    }

    public static function read(mixed $value): ?array
    {
        if (is_string($value) || $value === null) {
            return ProgrammeItems::decode($value);
        }
        if (!is_array($value) || !isset($value['state']) || !in_array($value['state'], ['null', 'items'], true)) {
            throw new \UnexpectedValueException('PROGRAMME_ITEMS: invalid editor value');
        }
        if (isset($value['editorVersion'])
            && ($value['editorVersion'] !== '1' || ($value['complete'] ?? null) !== '1')) {
            throw new \UnexpectedValueException('PROGRAMME_ITEMS: incomplete form; check PHP max_input_vars');
        }
        if ($value['state'] === 'null') {
            return null;
        }
        $rows = $value['items'] ?? [];
        if (!is_array($rows)) {
            throw new \UnexpectedValueException('PROGRAMME_ITEMS: invalid editor rows');
        }
        if (isset($value['editorVersion'])
            && (!is_string($value['count'] ?? null)
                || !ctype_digit($value['count'])
                || (int) $value['count'] !== count($rows))) {
            throw new \UnexpectedValueException('PROGRAMME_ITEMS: incomplete row count');
        }
        $items = [];
        foreach ($rows as $row) {
            if (!is_array($row)) {
                throw new \UnexpectedValueException('PROGRAMME_ITEMS: invalid editor row');
            }
            $id = $row['id'] ?? null;
            if ($id === '') {
                $id = bin2hex(random_bytes(16));
            }
            $translations = [];
            foreach (['ru', 'en'] as $locale) {
                foreach (['title', 'description'] as $field) {
                    $inherit = $row[$locale][$field.'Inherit'] ?? '0';
                    if (!in_array($inherit, ['0', '1'], true)) {
                        throw new \UnexpectedValueException('PROGRAMME_ITEMS: invalid inheritance mode');
                    }
                    $translations[$locale][$field] = $inherit === '1' ? null : ($row[$locale][$field] ?? null);
                }
            }
            // An untouched absent EN object must not become a source change.
            if (($row['enPresent'] ?? '1') === '0'
                && $translations['en'] === ['title' => null, 'description' => null]) {
                unset($translations['en']);
            }
            $items[] = ['id' => $id, 'startsAt' => $row['startsAt'] ?? null, 'translations' => $translations];
        }

        return ProgrammeItems::validate($items);
    }

    public static function render(array $property, array $value, array $control): string
    {
        \Bitrix\Main\Page\Asset::getInstance()->addJs('/local/js/eventhub/programme-editor.js');
        $name = (string) $control['VALUE'];
        $error = '';
        try {
            $items = self::read($value['VALUE'] ?? null);
        } catch (\UnexpectedValueException $exception) {
            $error = '<strong role="alert">'.self::escape($exception->getMessage()).'</strong>';
            $submitted = $value['VALUE'] ?? null;
            if (!is_array($submitted) || !isset($submitted['state'])) {
                // Never replace a corrupt stored document with an empty programme.
                return $error.'<input type="hidden" name="'.self::escape($name).'" value="{">';
            }
            $items = $submitted['state'] === 'null' ? null : [];
            foreach (is_array($submitted['items'] ?? null) ? $submitted['items'] : [] as $row) {
                if (!is_array($row)) {
                    continue;
                }
                $item = ['id' => self::formText($row['id'] ?? ''), 'startsAt' => self::formText($row['startsAt'] ?? '')];
                foreach (['ru', 'en'] as $locale) {
                    foreach (['title', 'description'] as $field) {
                        $item['translations'][$locale][$field] = ($row[$locale][$field.'Inherit'] ?? '0') === '1'
                            ? null : self::formText($row[$locale][$field] ?? '');
                    }
                }
                $items[] = $item;
            }
        }
        $html = $error.'<div data-programme-editor><label>Программа <select data-programme-state name="'.self::escape($name).'[state]">';
        foreach (['null' => 'Не задана', 'items' => 'Список пунктов'] as $state => $label) {
            $selected = ($items === null ? 'null' : 'items') === $state ? ' selected' : '';
            $html .= '<option value="'.$state.'"'.$selected.'>'.$label.'</option>';
        }
        $html .= '</select></label>';
        $html .= '<input type="hidden" name="'.self::escape($name).'[editorVersion]" value="1">';
        $html .= '<input type="hidden" data-programme-count name="'.self::escape($name).'[count]" value="'.count($items ?? []).'">';
        $html .= '<div data-programme-rows>';
        foreach ($items ?? [] as $index => $item) {
            $html .= self::row($name, (string) $index, $item);
        }
        $html .= '</div><input type="hidden" name="'.self::escape($name).'[complete]" value="1">';
        $html .= '<button type="button" data-programme-add title="Добавить пункт">+</button>';
        $html .= '<template data-programme-template>'.self::row($name, '__ROW__', [
            'id' => '', 'startsAt' => '', 'translations' => ['ru' => ['title' => '', 'description' => null]],
        ]).'</template></div>';

        return $html;
    }

    private static function row(string $name, string $index, array $item): string
    {
        $base = self::escape($name.'[items]['.$index.']');
        $html = '<fieldset data-programme-row><legend>Пункт программы</legend>';
        $html .= '<input type="hidden" name="'.$base.'[id]" value="'.self::escape($item['id']).'">';
        $html .= '<input type="hidden" name="'.$base.'[enPresent]" value="'.(array_key_exists('en', $item['translations']) ? '1' : '0').'">';
        $html .= '<label>Начало (RFC3339) <input type="text" name="'.$base.'[startsAt]" value="'.self::escape($item['startsAt']).'"></label>';
        foreach (['ru' => 'RU', 'en' => 'EN'] as $locale => $label) {
            foreach (['title' => 'Название', 'description' => 'Описание'] as $field => $caption) {
                $text = $item['translations'][$locale][$field] ?? null;
                $html .= '<div><label>'.$caption.' ('.$label.') <textarea rows="2" name="'.$base.'['.$locale.']['.$field.']">'.self::escape($text ?? '').'</textarea></label>';
                if ($locale === 'en' || $field === 'description') {
                    $html .= '<label><select name="'.$base.'['.$locale.']['.$field.'Inherit]">';
                    $html .= '<option value="0"'.($text !== null ? ' selected' : '').'>Собственное значение</option>';
                    $html .= '<option value="1"'.($text === null ? ' selected' : '').'>'.($locale === 'en' ? 'Наследовать RU' : 'Не задано').'</option></select></label>';
                }
                $html .= '</div>';
            }
        }
        $html .= '<button type="button" data-programme-up title="Переместить вверх">&#8593;</button> ';
        $html .= '<button type="button" data-programme-down title="Переместить вниз">&#8595;</button> ';
        $html .= '<button type="button" data-programme-remove title="Удалить пункт">&#215;</button></fieldset>';

        return $html;
    }

    private static function escape(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    private static function formText(mixed $value): string
    {
        return is_string($value) ? $value : '';
    }
}
