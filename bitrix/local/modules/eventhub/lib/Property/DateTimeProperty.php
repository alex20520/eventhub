<?php

declare(strict_types=1);

namespace EventHub\Property;

final class DateTimeProperty
{
    public static function description(): array
    {
        return [
            'PROPERTY_TYPE' => 'S', 'USER_TYPE' => 'EventHubDateTime', 'DESCRIPTION' => 'EventHub: дата и время',
            'GetPropertyFieldHtml' => [self::class, 'render'],
        ];
    }

    public static function timezoneDescription(): array
    {
        return [
            'PROPERTY_TYPE' => 'S', 'USER_TYPE' => 'EventHubTimezone', 'DESCRIPTION' => 'EventHub: часовой пояс',
            'GetPropertyFieldHtml' => [self::class, 'renderTimezone'],
        ];
    }

    public static function renderTimezone(array $property, array $value, array $control): string
    {
        $selected = (string) ($value['VALUE'] ?? '');
        $selected = $selected === '' ? 'Europe/Moscow' : $selected;
        $zones = array_unique(array_merge(['Europe/Moscow', 'Asia/Vladivostok', $selected], \DateTimeZone::listIdentifiers()));
        $labels = ['Europe/Moscow' => 'Москва', 'Asia/Vladivostok' => 'Владивосток'];
        $html = '<select data-eventhub-zone aria-label="Часовой пояс мероприятия" name="'.htmlspecialchars($control['VALUE'], ENT_QUOTES, 'UTF-8').'">';
        foreach ($zones as $zone) {
            $id = htmlspecialchars($zone, ENT_QUOTES, 'UTF-8');
            $html .= '<option value="'.$id.'"'.($zone === $selected ? ' selected' : '').'>'
                .(isset($labels[$zone]) ? $labels[$zone].' ('.$id.')' : $id).'</option>';
        }

        return $html.'</select>';
    }

    public static function render(array $property, array $value, array $control): string
    {
        return self::input((string) $control['VALUE'], (string) ($value['VALUE'] ?? ''));
    }

    public static function input(string $name, string $value): string
    {
        \Bitrix\Main\UI\Extension::load('ui.date-picker');
        \Bitrix\Main\Page\Asset::getInstance()->addJs('/local/js/eventhub/date-time.js');
        return '<span data-eventhub-time><input type="text" aria-label="Дата и время" placeholder="2027-01-20T12:00:00+10:00" name="'
            .htmlspecialchars($name, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8').'" value="'
            .htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8').'"></span>';
    }
}
